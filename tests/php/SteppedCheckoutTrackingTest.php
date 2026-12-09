<?php

declare(strict_types=1);

namespace SilverShop\ConversionTracking\Tests;

use SilverShop\Cart\ShoppingCart;
use SilverShop\ConversionTracking\Extension\PurchaseConfirmationExtension;
use SilverShop\ConversionTracking\Extension\SteppedCheckoutTrackingExtension;
use SilverShop\ConversionTracking\Service\ConsentGate;
use SilverShop\Extension\SteppedCheckoutExtension;
use SilverShop\Model\Address;
use SilverShop\Model\Order;
use SilverShop\Page\CheckoutPage;
use SilverShop\Page\CheckoutPageController;
use SilverShop\Page\Product;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Email\Email;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\View\Requirements;
use SilverStripe\View\Requirements_Backend;

/**
 * The checkout events in core's stepped checkout: begin_checkout on the first step page, add_shipping_info after the
 * delivery step, add_payment_info after the payment step (or on the summary), each once per order (no repeat on a
 * reload or going back), nothing for a redirect or a form submit, and the client Purchase once per order per session
 * on the paid order page.
 */
class SteppedCheckoutTrackingTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static bool $use_draft_site = true;

    protected static $required_extensions = [
        CheckoutPageController::class => [SteppedCheckoutExtension::class],
    ];

    private const STEPS = [
        'membership',
        'contactdetails',
        'shippingaddress',
        'billingaddress',
        'shippingmethod',
        'paymentmethod',
        'summary',
    ];

    private Order $order;

    private Session $session;

    /**
     * @var array<int, string> the events sent by the pages shown so far, in order
     */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Config::modify()->set(Product::class, 'global_allow_purchase', true);
        // The assume-consent path, so the events are emitted live into the page head.
        Config::modify()->set(ConsentGate::class, 'consent_state_class', '\\NoConsentModule');
        Config::modify()->set(ConsentGate::class, 'assume_consent_without_module', true);
        $this->steps(self::STEPS);

        $product = Product::create([
            'Title' => 'Rain Jacket',
            'BasePrice' => 12.95,
            'InternalItemID' => 'RJ-001',
            'AllowPurchase' => true,
        ]);
        $product->write();
        $product->publishRecursive();

        $this->order = Order::create(['Email' => 'jo@example.com']);
        $this->order->write();
        $item = $product->createItem(2);
        $item->OrderID = $this->order->ID;
        $item->write();
        $this->order->calculate();
        $this->order->write();
        ShoppingCart::singleton()->setCurrent($this->order);

        $this->session = new Session([]);
    }

    public function testTheFirstStepSendsBeginCheckoutOnce(): void
    {
        $this->show('contactdetails');
        $this->assertSame(['begin_checkout'], $this->sent());

        $this->show('contactdetails');
        $this->show('shippingaddress');
        $this->assertSame(['begin_checkout'], $this->sent(), 'A reload or the next step sends no second one');
    }

    public function testTheCheckoutPageItselfIsTheFirstStep(): void
    {
        $this->show('index');

        $this->assertSame(['begin_checkout'], $this->sent());
    }

    public function testEachStepEventFiresOnceWhenItsStepIsDone(): void
    {
        $this->show('contactdetails');
        $this->show('shippingaddress');
        $this->giveDeliveryAddress();
        $this->show('shippingmethod');
        $this->assertSame(['begin_checkout'], $this->sent(), 'The delivery step itself is not done yet');

        $this->show('paymentmethod');
        $this->assertSame(['begin_checkout', 'add_shipping_info'], $this->sent());

        $this->show('summary');
        $this->assertSame(['begin_checkout', 'add_shipping_info', 'add_payment_info'], $this->sent());

        // Going back and through again, or reloading, sends nothing new.
        $this->show('shippingaddress');
        $this->show('paymentmethod');
        $this->show('summary');
        $this->assertSame(['begin_checkout', 'add_shipping_info', 'add_payment_info'], $this->sent());
    }

    public function testWithoutDeliveryAndPaymentStepsTheAddressAndSummaryCount(): void
    {
        $this->steps(['contactdetails', 'shippingaddress', 'billingaddress', 'summary']);
        $this->giveDeliveryAddress();

        // The billing step is skipped when it is the delivery address: the summary is the next page shown.
        $this->show('summary');

        $this->assertSame(['begin_checkout', 'add_shipping_info', 'add_payment_info'], $this->sent());
    }

    public function testNoShippingInfoWithoutADeliveryAddress(): void
    {
        $this->show('paymentmethod');

        $this->assertSame(['begin_checkout'], $this->sent());
    }

    public function testTheStepsAreConfigurable(): void
    {
        Config::modify()->set(SteppedCheckoutTrackingExtension::class, 'shipping_step', '');
        Config::modify()->set(SteppedCheckoutTrackingExtension::class, 'payment_step', 'shippingmethod');
        $this->giveDeliveryAddress();

        $this->show('paymentmethod');

        $this->assertSame(['begin_checkout', 'add_payment_info'], $this->sent());
    }

    public function testRedirectsSubmitsAndOtherPagesSendNothing(): void
    {
        $this->show('summary', 'GET', new HTTPResponse('', 302));
        $this->show('contactdetails', 'POST');
        $this->show('ContactDetailsForm');
        $this->show('payment');
        $this->show('order');
        $this->assertSame([], $this->sent());

        $this->steps([]);
        $this->show('contactdetails');
        $this->assertSame([], $this->sent(), 'Without steps it is the one-page checkout');
    }

    public function testTheOnePageHookLeavesBeginCheckoutToTheSteps(): void
    {
        $this->page(function (): void {
            $controller = $this->controller('GET', 'contactdetails');
            $form = Form::create($controller, 'OrderForm', FieldList::create(), FieldList::create());
            $controller->extend('updateOrderForm', $form);
        });

        $this->assertSame([], $this->sent());
    }

    public function testThePaidOrderPageSendsPurchaseOncePerSession(): void
    {
        // The paid transition sends the receipt, from the admin address.
        Config::modify()->set(Email::class, 'admin_email', 'shop@example.com');
        $this->order->Status = 'Paid';
        $this->order->write();

        $this->showOrderPage();
        $this->assertSame(['purchase'], $this->sent());

        $this->showOrderPage();
        $this->assertSame(['purchase'], $this->sent(), 'A reload sends no second Purchase');

        $this->session = new Session([]);
        $this->showOrderPage();
        $this->assertSame(['purchase', 'purchase'], $this->sent(), 'Another session (browser) still gets it');
    }

    /**
     * A step page as core renders it: its action, then the `afterCallActionHandler` hook with the action's result.
     */
    private function show(string $action, string $method = 'GET', mixed $result = []): void
    {
        $this->page(function () use ($action, $method, $result): void {
            $controller = $this->controller($method, $action);
            $request = $controller->getRequest();
            $controller->extend('afterCallActionHandler', $request, $action, $result);
        });
    }

    private function showOrderPage(): void
    {
        $this->page(function (): void {
            $controller = $this->controller('GET', 'order/' . $this->order->ID);
            $controller->getRequest()->setRouteParams(['Action' => 'order', 'ID' => $this->order->ID]);
            $extension = new PurchaseConfirmationExtension();
            $extension->setOwner($controller);
            $extension->onAfterInit();
        });
    }

    /**
     * One page load: its own Requirements, whose event tags are added to the events sent.
     */
    private function page(callable $load): void
    {
        Requirements::set_backend(Requirements_Backend::create());
        $load();
        foreach (array_keys(Requirements::backend()->getCustomHeadTags()) as $key) {
            if (preg_match('/^SilverShopCT-([a-z_]+)-/', (string) $key, $match)) {
                $this->sent[] = $match[1];
            }
        }
    }

    private function controller(string $method, string $action): CheckoutPageController
    {
        $request = new HTTPRequest($method, '/checkout/' . $action);
        $request->setSession($this->session);
        $controller = CheckoutPageController::create();
        $controller->setRequest($request);

        return $controller;
    }

    /**
     * The GA4 names of the events sent so far, in order.
     *
     * @return array<int, string>
     */
    private function sent(): array
    {
        return $this->sent;
    }

    private function giveDeliveryAddress(): void
    {
        $address = Address::create([
            'Address' => 'Damrak 1',
            'City' => 'Amsterdam',
            'PostalCode' => '1012 LG',
            'State' => 'NH',
            'Country' => 'NL',
        ]);
        $address->write();
        $this->order->ShippingAddressID = $address->ID;
        $this->order->write();
    }

    /**
     * @param array<int, string> $steps
     */
    private function steps(array $steps): void
    {
        Config::modify()->set(CheckoutPage::class, 'steps', array_fill_keys($steps, 'unused'));
    }
}
