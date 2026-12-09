<?php

declare(strict_types=1);

namespace SilverShop\ConversionTracking\Extension;

use SilverShop\ConversionTracking\EventName;
use SilverShop\ConversionTracking\Model\ConversionEvent;
use SilverShop\ConversionTracking\Service\CheckoutEventBuilder;
use SilverShop\ConversionTracking\Service\ConversionEventService;
use SilverShop\Extension\SteppedCheckoutExtension;
use SilverStripe\Core\Extension;

/**
 * InitiateCheckout / `begin_checkout` in the one-page checkout — minted once when the checkout form renders, via
 * core's {@see \SilverShop\Page\CheckoutPageController::OrderForm()} `updateOrderForm` hook. Items come from the
 * current cart ({@see \SilverShop\Model\Order::Items()}), value = {@see \SilverShop\Model\Order::Total()}. Emitted
 * inline (not deferred) because it renders in the same request. Guarded to fire at most once per order per request
 * (OrderForm may be built more than once).
 *
 * In the stepped checkout {@see SteppedCheckoutTrackingExtension} sends begin_checkout from the steps instead.
 *
 * @extends Extension<\SilverShop\Page\CheckoutPageController>
 */
class CheckoutTrackingExtension extends Extension
{
    /**
     * @var array<int, bool> order id => already emitted this request
     */
    private array $emitted = [];

    public function updateOrderForm($form): void
    {
        $owner = $this->getOwner();
        if (
            $owner->hasExtension(SteppedCheckoutExtension::class)
            && $owner->hasExtension(SteppedCheckoutTrackingExtension::class)
        ) {
            return;
        }

        $cart = $owner->Cart();
        if (!$cart || !$cart->exists()) {
            return;
        }
        $orderId = (int) $cart->ID;
        if (!empty($this->emitted[$orderId])) {
            return;
        }
        $this->emitted[$orderId] = true;

        $event = $this->buildEvent($cart, $owner->getRequest());
        if ($event instanceof ConversionEvent) {
            ConversionEventService::create()->track($event);
        }
    }

    /**
     * Build the normalised InitiateCheckout event from a cart (separated from the hook plumbing so it is directly
     * testable). Null when the cart has no resolvable buyable lines.
     */
    public function buildEvent($cart, ?\SilverStripe\Control\HTTPRequest $request = null): ?ConversionEvent
    {
        return CheckoutEventBuilder::create()->forCart($cart, EventName::INITIATE_CHECKOUT, $request);
    }
}
