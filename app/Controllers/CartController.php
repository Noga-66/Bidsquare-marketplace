<?php
declare(strict_types=1);

namespace BidSquare\Controllers;

use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Services\CartService;
use BidSquare\Services\CatalogValidationException;
use BidSquare\Services\SessionManager;
use BidSquare\Services\OrderService;
use BidSquare\Views\View;

final class CartController extends BaseController
{
    private $cart;
    private $sessions;
    private $orders;

    public function __construct(View $views, CartService $cart, SessionManager $sessions, OrderService $orders)
    {
        parent::__construct($views);
        $this->cart = $cart;
        $this->sessions = $sessions;
        $this->orders = $orders;
    }

    public function show(Request $request, ?string $error = null, array $old = array()): Response
    {
        $user = $request->attribute('auth_user');
        if (is_array($user) && !array_intersect(['buyer','seller'], $user['roles'] ?? [])) {
            return $this->render('errors/403', [
                'title' => 'Basket unavailable',
                'message' => 'A buyer or seller account is required to shop.',
                'authUser' => $user,
                'csrfToken' => $this->sessions->csrfToken(),
            ], 403);
        }
        $quantities = $this->cart->quantities();
        if ($quantities) {
            try { $this->orders->expireForProducts(array_keys($quantities)); }
            catch (CatalogValidationException $failure) { $error = $error ?? $failure->getMessage(); }
        }
        return $this->render('marketplace/cart', array(
            'title' => 'Shopping basket | BidSquare',
            'authUser' => $user,
            'csrfToken' => $this->sessions->csrfToken(),
            'cart' => $this->cart->summary(is_array($user) ? (int) $user['id'] : null),
            'message' => $this->sessions->flash('cart_message'),
            'error' => $error,
            'old' => $old,
        ), $error === null ? 200 : 422);
    }

    public function mutate(Request $request, string $action): Response
    {
        $form = $request->form();
        $user = $request->attribute('auth_user');
        $buyerId = is_array($user) ? (int) $user['id'] : null;
        if (is_array($user) && !array_intersect(['buyer','seller'], $user['roles'] ?? [])) {
            return $this->show($request);
        }
        try {
            if ($action === 'update') {
                if (!isset($form['quantities']) || !is_array($form['quantities'])) {
                    throw new CatalogValidationException('Enter valid whole quantities for your basket.');
                }
                $this->cart->quote($form['quantities'], $buyerId);
                $stored = $this->cart->quantities();
                if ($stored) { $this->orders->expireForProducts(array_keys($stored)); }
                $this->cart->update($form['quantities'], $buyerId);
                $message = 'Basket quantities updated.';
                if (($form['continue'] ?? null) === 'checkout') {
                    return new Response('', 303, array('Location' => '/checkout?cart=1', 'Cache-Control' => 'no-store'));
                }
            } else {
                $id = $form['product_id'] ?? '';
                if (!is_string($id) || !preg_match('/\A[1-9][0-9]{0,17}\z/', $id)) {
                    throw new CatalogValidationException('Choose a valid product.');
                }
                if ($action === 'add') {
                    $quantity = $form['quantity'] ?? '1';
                    if (!is_string($quantity)) { throw new CatalogValidationException('Enter a whole quantity.'); }
                    $this->cart->quote(array((int) $id => $quantity), $buyerId);
                    $this->orders->expireForProducts(array((int) $id));
                    $this->cart->add((int) $id, $quantity, $buyerId);
                    $message = 'Item added. Stock is reserved only when you submit checkout.';
                } elseif ($action === 'remove') {
                    $this->cart->remove((int) $id);
                    $message = 'Item removed from your basket.';
                } else {
                    throw new CatalogValidationException('Basket action was not found.');
                }
            }
            $this->sessions->flash('cart_message', $message);
            return new Response('', 303, array('Location' => '/cart', 'Cache-Control' => 'no-store'));
        } catch (CatalogValidationException $error) {
            return $this->show($request, $error->getMessage(), $action === 'update' ? $form : array());
        }
    }
}
