<?php
declare(strict_types=1);

namespace BidSquare\Controllers;

use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Services\AuctionService;
use BidSquare\Services\CatalogValidationException;
use BidSquare\Services\AuthorizationException;
use BidSquare\Services\SessionManager;
use BidSquare\Views\View;

final class AuctionController extends BaseController
{
    private $auctions;
    private $products;
    private $sessions;

    public function __construct(View $views, AuctionService $auctions, \BidSquare\Services\ProductListingService $products, SessionManager $sessions)
    {
        parent::__construct($views);
        $this->auctions = $auctions;
        $this->products = $products;
        $this->sessions = $sessions;
    }

    public function setupForm(Request $request, ?string $error = null, array $old = array(), ?int $forcedProductId = null): Response
    {
        $user = self::authUser($request);
        $productId = $forcedProductId !== null ? $forcedProductId : self::id($request->query(), 'product_id');
        $product = $productId === null ? null : $this->products->sellerProduct((int) $user['id'], $productId);
        if ($product === null || $product['purchase_type'] !== 'auction'
            || !in_array($product['status'], array('draft', 'rejected'), true)) {
            return $this->notFound($request);
        }
        // Invalid scalar fields can arrive as arrays; preserve only safe form text on validation errors.
        $old = array_filter($old, 'is_string');
        return $this->render('auction/setup', array(
            'title' => 'Auction setup | BidSquare', 'csrfToken' => $this->sessions->csrfToken(),
            'product' => $product, 'auction' => $this->auctions->sellerAuctionForProduct((int) $user['id'], $productId),
            'error' => $error, 'old' => $old, 'authUser' => $user,
        ), $error === null ? 200 : 422);
    }

    public function create(Request $request): Response
    {
        $form = $request->form();
        $productId = self::id($form, 'product_id');
        $user = self::authUser($request);
        try {
            if ($productId === null) { throw new CatalogValidationException('Choose a valid listing.'); }
            $this->auctions->createAuction((int) $user['id'], $productId, $form);
            return self::redirect('/products/edit?id=' . $productId);
        } catch (CatalogValidationException $exception) {
            return $this->setupForm($request, $exception->getMessage(), $form, $productId);
        }
    }

    public function update(Request $request): Response
    {
        $form = $request->form();
        $productId = self::id($form, 'product_id');
        $user = self::authUser($request);
        try {
            if ($productId === null) { throw new CatalogValidationException('Choose a valid listing.'); }
            $this->auctions->updateScheduledAuction((int) $user['id'], $productId, $form);
            return self::redirect('/auctions/setup?product_id=' . $productId);
        } catch (CatalogValidationException $exception) {
            return $this->setupForm($request, $exception->getMessage(), $form, $productId);
        }
    }

    /** Public JSON snapshot polled by the auction page: price, status, bid count and recent bids. */
    public function state(Request $request): Response
    {
        $auctionId = self::id($request->query(), 'id');
        $auction = $auctionId === null ? null : $this->auctions->publicAuction($auctionId);
        $authUser = $request->attribute('auth_user');
        $viewerId = is_array($authUser) ? (int) $authUser['id'] : null;
        if ($auction === null && $auctionId !== null && $viewerId !== null
            && array_intersect(array('buyer', 'seller', 'admin'), $authUser['roles'])) {
            $auction = $this->auctions->participantAuction($viewerId, $auctionId);
        }
        if ($auction === null) { return Response::json(array('error' => 'Auction not found.'), 404)->withHeader('Cache-Control', 'no-store'); }
        $activity = $this->auctions->bidActivity($auctionId, $viewerId);
        return Response::json(array(
            'status' => (string) $auction['status'],
            'current_price' => (string) $auction['current_price'],
            'ends_at' => (string) $auction['ends_at'],
            'starts_at' => (string) $auction['starts_at'],
            'bid_count' => $activity['bid_count'],
            'recent_bids' => $activity['recent_bids'],
            'open' => (bool) $auction['accepts_bids'],
        ))->withHeader('Cache-Control', 'no-store');
    }

    public function show(Request $request, ?string $error = null, ?int $forcedAuctionId = null, string $oldAmount = ''): Response
    {
        $auctionId = $forcedAuctionId !== null ? $forcedAuctionId : self::id($request->query(), 'id');
        $auction = $auctionId === null ? null : $this->auctions->publicAuction($auctionId);
        $authUser = $request->attribute('auth_user');
        if ($auction === null && $auctionId !== null && is_array($authUser)
            && array_intersect(array('buyer','seller','admin'), $authUser['roles'])) {
            $auction = $this->auctions->participantAuction((int)$authUser['id'], $auctionId);
        }
        if ($auction === null) { return $this->notFound($request); }
        // Use catalog visibility for images; historical participant access does not expose private uploads.
        $publicProduct = $this->products->publicProduct((int) $auction['product_id']);
        $page = min(100000, self::id($request->query(),'page') ?? 1);
        return $this->render('auction/show', array(
            'title' => $auction['title'] . ' | Auction | BidSquare', 'auction' => $auction,
            'bids' => $this->auctions->bidHistory($auctionId, is_array($authUser) ? (int)$authUser['id'] : null, $page), 'authUser' => $authUser,
            'bidActivity' => $this->auctions->bidActivity($auctionId, is_array($authUser) ? (int) $authUser['id'] : null),
            'pageNumber' => $page,
            'productImages' => $publicProduct !== null ? $publicProduct['images'] : array(),
            'demoImageUrl' => \BidSquare\Support\DemoAssets::url((int)$auction['product_id']),
            'csrfToken' => $this->sessions->isStarted() ? $this->sessions->csrfToken() : null,
            'error' => $error,
            'oldAmount' => $oldAmount,
        ), $error === null ? 200 : 422);
    }

    public function bid(Request $request): Response
    {
        $form = $request->form();
        $auctionId = self::id($form, 'auction_id');
        $amount = isset($form['amount']) && is_string($form['amount']) ? $form['amount'] : '';
        $user = self::authUser($request);
        try {
            if ($auctionId === null) { throw new CatalogValidationException('Choose a valid auction.'); }
            $this->auctions->placeBid((int) $user['id'], $auctionId, $amount);
            return self::redirect('/auction?id=' . $auctionId);
        } catch (CatalogValidationException $exception) {
            return $auctionId === null ? $this->notFound($request) : $this->show($request, $exception->getMessage(), $auctionId, $amount);
        } catch (AuthorizationException $exception) {
            return $auctionId === null ? $this->notFound($request) : $this->show($request, 'You cannot bid on this auction.', $auctionId, $amount);
        }
    }

    private static function authUser(Request $request): array
    {
        $user = $request->attribute('auth_user');
        return is_array($user) && isset($user['id']) ? $user : array('id' => 0);
    }

    private static function id(array $values, string $key): ?int
    {
        return isset($values[$key]) && is_string($values[$key]) && ctype_digit($values[$key]) && (int) $values[$key] > 0
            ? (int) $values[$key] : null;
    }

    private function notFound(Request $request): Response
    {
        return $this->render('errors/404', array(
            'title' => 'Page not found',
            'authUser' => $request->attribute('auth_user'),
            'csrfToken' => $this->sessions->isStarted() ? $this->sessions->csrfToken() : null,
        ), 404);
    }

    private static function redirect(string $path): Response
    {
        return new Response('', 303, array('Location' => $path, 'Cache-Control' => 'no-store'));
    }
}
