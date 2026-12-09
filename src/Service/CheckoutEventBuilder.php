<?php

declare(strict_types=1);

namespace SilverShop\ConversionTracking\Service;

use SilverShop\ConversionTracking\EventName;
use SilverShop\ConversionTracking\Model\ConversionEvent;
use SilverShop\ConversionTracking\Model\ConversionUser;
use SilverShop\Extension\ShopConfigExtension;
use SilverShop\Model\Buyable;
use SilverShop\Model\Order;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataObject;

/**
 * Builds a checkout {@see ConversionEvent} from the cart: begin_checkout (both checkouts), and add_shipping_info /
 * add_payment_info (the stepped checkout's steps). Items come from the order lines (ids = the shared feed id), value =
 * {@see Order::Total()} at that point of the checkout.
 */
class CheckoutEventBuilder
{
    use Injectable;

    /**
     * The event for this cart, or null when it has no resolvable buyable lines.
     */
    public function forCart(
        Order $cart,
        EventName $name = EventName::INITIATE_CHECKOUT,
        ?HTTPRequest $request = null
    ): ?ConversionEvent {
        $factory = ConversionItemFactory::create();
        $items = [];
        foreach ($cart->Items() as $orderItem) {
            $buyable = $orderItem->Buyable();
            if (!$buyable instanceof Buyable || !$buyable instanceof DataObject || !$buyable->exists()) {
                continue;
            }
            $items[] = $factory->forBuyable($buyable, (int) $orderItem->Quantity, (float) $orderItem->UnitPrice());
        }
        if ($items === []) {
            return null;
        }

        return new ConversionEvent(
            name: $name,
            // e.g. begincheckout.12.<random>, addshippinginfo.12.<random>
            eventId: str_replace('_', '', $name->value) . '.' . (int) $cart->ID . '.'
                . substr(md5(uniqid('', true)), 0, 12),
            items: $items,
            value: round((float) $cart->Total(), 2),
            currency: ShopConfigExtension::get_site_currency(),
            contentType: ConversionEvent::CONTENT_TYPE_PRODUCT,
            user: (new ConversionUser())->withRequest($request),
            sourceUrl: $request ? Director::absoluteURL($request->getURL()) : '',
            occurredAt: time(),
        );
    }
}
