<?php

declare(strict_types=1);

namespace SilverShop\ConversionTracking\Extension;

use SilverShop\ConversionTracking\EventName;
use SilverShop\ConversionTracking\Model\ConversionEvent;
use SilverShop\ConversionTracking\Service\CheckoutEventBuilder;
use SilverShop\ConversionTracking\Service\ConversionEventService;
use SilverShop\Extension\SteppedCheckoutExtension;
use SilverShop\Model\Order;
use SilverShop\Page\CheckoutPage;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extension;

/**
 * The checkout events in core's stepped checkout. Each is sent once per order, on the first step page the customer
 * sees at or past the point it marks:
 *
 *  - InitiateCheckout / `begin_checkout`: the first step page;
 *  - `add_shipping_info`: a step after the delivery step ({@see self::$shipping_step}), once the order has a delivery
 *    address;
 *  - AddPaymentInfo / `add_payment_info`: a step after the payment method step, or the summary step when the checkout
 *    has none ({@see self::$payment_step}).
 *
 * Purchase stays on the paid order page ({@see PurchaseConfirmationExtension}) and the paid transition
 * ({@see PurchaseTrackingExtension}), as with the one-page checkout.
 *
 * The events go out on a rendered step page (the `afterCallActionHandler` hook of a step action that renders), so a
 * step that redirects (the summary to an incomplete step, the payment step with one payment method) sends nothing.
 * The events sent are kept in the session for the current cart, so a reload or going back to a step sends none
 * again. Consent works as for the one-page checkout: {@see ConversionEventService::track()}.
 *
 * @extends Extension<\SilverShop\Page\CheckoutPageController>
 */
class SteppedCheckoutTrackingExtension extends Extension
{
    use Configurable;

    /**
     * The step after which add_shipping_info is sent: 'auto' (silvershop/shipping's 'shippingmethod' step when the
     * checkout has it, else 'shippingaddress'), another step name, or '' for none.
     */
    private static string $shipping_step = 'auto';

    /**
     * The step after which add_payment_info is sent: 'auto' ('paymentmethod' when the checkout has it, else the event
     * is sent on the 'summary' step), another step name, or '' for none.
     */
    private static string $payment_step = 'auto';

    /**
     * Session key holding the events sent for the current cart.
     */
    private static string $session_key = 'SilverShop.ConversionTracking.CheckoutSteps';

    /**
     * @param mixed $action the action handled
     * @param mixed $result its result: an array or a template result when the step renders
     */
    public function afterCallActionHandler(HTTPRequest $request, $action, $result): void
    {
        if (!$request->isGET() || $request->isAjax() || !$request->hasSession()) {
            return;
        }
        $owner = $this->getOwner();
        if (
            $result instanceof HTTPResponse
            || $owner->redirectedTo()
            || !$owner->hasExtension(SteppedCheckoutExtension::class)
        ) {
            return;
        }
        $steps = array_values(array_map('strval', array_keys((array) CheckoutPage::config()->get('steps'))));
        $step = $this->stepFor(strtolower((string) $action), $steps);
        if ($step === null) {
            return;
        }
        $cart = $owner->Cart();
        if (!$cart instanceof Order || !$cart->exists()) {
            return;
        }

        $session = $request->getSession();
        $key = (string) static::config()->get('session_key');
        $record = $session->get($key);
        $sent = is_array($record) && (int) ($record['order'] ?? 0) === (int) $cart->ID
            ? array_values((array) ($record['sent'] ?? []))
            : [];

        $service = ConversionEventService::create();
        foreach ($this->dueEvents($step, $steps, $cart) as $name) {
            if (in_array($name->value, $sent, true)) {
                continue;
            }
            $event = CheckoutEventBuilder::create()->forCart($cart, $name, $request);
            if (!$event instanceof ConversionEvent) {
                continue;
            }
            $sent[] = $name->value;
            $service->track($event);
        }
        $session->set($key, ['order' => (int) $cart->ID, 'sent' => $sent]);
    }

    /**
     * The checkout events due on this step, in checkout order.
     *
     * @param array<int, string> $steps
     * @return array<int, EventName>
     */
    private function dueEvents(string $step, array $steps, Order $order): array
    {
        $position = (int) array_search($step, $steps, true);
        $due = [EventName::INITIATE_CHECKOUT];

        $shipping = $this->shippingStep($steps);
        if ($shipping !== null && $position > $shipping && (int) $order->ShippingAddressID > 0) {
            $due[] = EventName::ADD_SHIPPING_INFO;
        }

        $payment = $this->paymentFrom($steps);
        if ($payment !== null && $position >= $payment) {
            $due[] = EventName::ADD_PAYMENT_INFO;
        }

        return $due;
    }

    /**
     * The step an action shows: the action itself, or the first step for the checkout page's own URL. Null for an
     * action that is no step (a form submit, the order page, the onsite payment page).
     *
     * @param array<int, string> $steps
     */
    private function stepFor(string $action, array $steps): ?string
    {
        if ($steps === []) {
            return null;
        }
        if ($action === '' || $action === 'index') {
            $action = (string) CheckoutPage::config()->get('first_step') ?: $steps[0];
        }

        return in_array($action, $steps, true) ? $action : null;
    }

    /**
     * The position of the delivery step: add_shipping_info is due on the steps after it.
     *
     * @param array<int, string> $steps
     */
    private function shippingStep(array $steps): ?int
    {
        $step = (string) static::config()->get('shipping_step');
        if ($step === 'auto') {
            $step = in_array('shippingmethod', $steps, true) ? 'shippingmethod' : 'shippingaddress';
        }
        $position = array_search($step, $steps, true);

        return $position === false ? null : (int) $position;
    }

    /**
     * The first position add_payment_info is due on: the step after the payment step, or the summary step for 'auto'
     * when the checkout has no payment method step.
     *
     * @param array<int, string> $steps
     */
    private function paymentFrom(array $steps): ?int
    {
        $step = (string) static::config()->get('payment_step');
        if ($step === 'auto' && !in_array('paymentmethod', $steps, true)) {
            $summary = array_search('summary', $steps, true);

            return $summary === false ? null : (int) $summary;
        }
        if ($step === 'auto') {
            $step = 'paymentmethod';
        }
        $position = array_search($step, $steps, true);

        return $position === false ? null : (int) $position + 1;
    }
}
