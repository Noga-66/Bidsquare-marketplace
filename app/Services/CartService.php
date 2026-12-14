<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Support\Money;

/** A session basket records intent only; OrderService remains authoritative for reservations and totals. */
final class CartService
{
    private $products;
    private $sessions;

    public function __construct(ProductListingService $products, SessionManager $sessions)
    {
        $this->products = $products;
        $this->sessions = $sessions;
    }

    public function quantities(): array
    {
        return $this->sessions->cartQuantities();
    }

    public function add(int $productId, string $quantity, ?int $buyerId = null): void
    {
        $line = self::validatedQuantities(array($productId => $quantity));
        $quantities = $this->quantities();
        $quantity = (string) ((int) ($quantities[$productId] ?? '0') + (int) $line[$productId]);
        if ((int) $quantity > 999999) {
            throw new CatalogValidationException('Each basket quantity must be between 1 and 999999.');
        }
        $quantities[$productId] = $quantity;
        $quantities = self::validatedQuantities($quantities);
        $this->assertPurchasable($quantities, $buyerId);
        $this->sessions->replaceCartQuantities($quantities);
    }

    /** Update a subset of existing lines atomically; omitted lines stay in the basket. */
    public function update(array $quantities, ?int $buyerId = null): void
    {
        $changes = self::validatedQuantities($quantities);
        $current = $this->quantities();
        foreach ($changes as $id => $quantity) {
            if (!array_key_exists($id, $current)) {
                throw new CatalogValidationException('Refresh your basket before changing its products.');
            }
            $current[$id] = $quantity;
        }
        if (!$changes) { return; }
        $this->assertPurchasable($current, $buyerId);
        $this->sessions->replaceCartQuantities($current);
    }

    public function remove(int $productId): void
    {
        self::validatedQuantities(array($productId => '1'));
        $quantities = $this->quantities();
        unset($quantities[$productId]);
        $this->sessions->replaceCartQuantities($quantities);
    }

    /** Call after checkout commits; quantities added beyond the committed amount are preserved. */
    public function removeCheckedOut(array $quantities): void
    {
        $committed = self::validatedQuantities($quantities);
        $current = $this->quantities();
        foreach ($committed as $id => $quantity) {
            if (!isset($current[$id])) { continue; }
            $remaining = (int) $current[$id] - (int) $quantity;
            if ($remaining <= 0) { unset($current[$id]); }
            else { $current[$id] = (string) $remaining; }
        }
        $this->sessions->replaceCartQuantities($current);
    }

    public function summary(?int $buyerId = null): array
    {
        return $this->quote($this->quantities(), $buyerId);
    }

    /** Read-only catalog quote for a submitted selection; never creates a stock reservation. */
    public function quote(array $quantities, ?int $buyerId = null): array
    {
        return $this->describe(self::validatedQuantities($quantities), $buyerId);
    }

    private function assertPurchasable(array $quantities, ?int $buyerId): void
    {
        $summary = $this->describe($quantities, $buyerId);
        if (!$summary['can_checkout']) {
            throw new CatalogValidationException($summary['errors'][0] ?? 'Choose an available product for your basket.');
        }
    }

    private function describe(array $quantities, ?int $buyerId): array
    {
        $items = array();
        $errors = array();
        $subtotal = 0;
        $sellerId = null;
        $mixedSellers = false;
        $canCheckout = count($quantities) > 0;
        foreach ($quantities as $id => $quantity) {
            $product = $this->products->publicProduct((int) $id);
            $item = array('id' => (int) $id, 'title' => 'Listing #' . $id, 'price' => null,
                'image_id' => null, 'demo_image_url' => null, 'quantity' => $quantity,
                'available_quantity' => 0, 'line_total' => null, 'available' => false, 'eligible' => false, 'error' => null);
            if ($product === null) {
                $item['error'] = 'This listing is unavailable. Remove it before checking out.';
            } else {
                $item['title'] = (string) $product['title'];
                $item['image_id'] = $product['image_id'] === null ? null : (int) $product['image_id'];
                $item['demo_image_url'] = $product['demo_image_url'] ?? null;
                $item['available_quantity'] = max(0, min(999999, (int) $product['stock_on_hand']));
                $productSeller = (int) $product['seller_id'];
                if ($sellerId === null) { $sellerId = $productSeller; }
                elseif ($sellerId !== $productSeller) { $mixedSellers = true; }

                if ($product['purchase_type'] !== 'fixed') {
                    $item['error'] = 'Auctions are purchased through bidding and cannot be added to a basket.';
                } elseif ($product['delivery_option'] === 'pickup') {
                    $item['error'] = 'Pickup-only listings cannot be bought online.';
                } elseif ($buyerId !== null && $productSeller === $buyerId) {
                    $item['error'] = 'You cannot buy your own listing.';
                }
                $item['eligible'] = $item['error'] === null;
                if ($item['eligible'] && (int) $quantity > $item['available_quantity']) {
                    $item['error'] = 'The requested quantity is unavailable. Reduce it or remove this listing.';
                }

                if ($product['purchase_type'] === 'fixed' && is_string($product['price'])) {
                    try {
                        $price = Money::cents($product['price']);
                        $item['price'] = Money::decimal($price);
                        if ($price > intdiv(Money::MAX_CENTS, (int) $quantity)) {
                            throw new CatalogValidationException('The basket total exceeds the supported EGP amount.');
                        }
                        $lineTotal = $price * (int) $quantity;
                        $item['line_total'] = Money::decimal($lineTotal);
                        if ($subtotal > Money::MAX_CENTS - $lineTotal) {
                            throw new CatalogValidationException('The basket total exceeds the supported EGP amount.');
                        }
                        $subtotal += $lineTotal;
                    } catch (CatalogValidationException $exception) {
                        $item['error'] = $item['error'] ?? $exception->getMessage();
                        $canCheckout = false;
                    }
                } elseif ($product['purchase_type'] === 'fixed') {
                    $item['error'] = $item['error'] ?? 'This listing has no valid EGP price.';
                }
                $item['available'] = $item['error'] === null;
            }
            if ($item['error'] !== null) {
                $canCheckout = false;
                $errors[] = 'Listing #' . $id . ': ' . $item['error'];
            }
            $items[] = $item;
        }
        if ($mixedSellers) {
            $errors[] = 'A basket must contain products from one seller. Remove the other seller\'s products before continuing.';
            $canCheckout = false;
        }
        return array('items' => $items, 'quantities' => $quantities, 'subtotal' => Money::decimal($subtotal),
            'can_checkout' => $canCheckout, 'seller_id' => $mixedSellers ? null : $sellerId,
            'errors' => array_values(array_unique($errors)));
    }

    private static function validatedQuantities(array $quantities): array
    {
        if (count($quantities) > 20) {
            throw new CatalogValidationException('A basket can contain at most twenty distinct products.');
        }
        $validated = array();
        foreach ($quantities as $id => $quantity) {
            if (!preg_match('/\A[1-9][0-9]{0,17}\z/', (string) $id) || !is_string($quantity)
                || !preg_match('/\A[1-9][0-9]{0,5}\z/', $quantity)) {
                throw new CatalogValidationException('Choose valid products and whole quantities from 1 to 999999.');
            }
            $validated[(int) $id] = $quantity;
        }
        ksort($validated, SORT_NUMERIC);
        return $validated;
    }
}
