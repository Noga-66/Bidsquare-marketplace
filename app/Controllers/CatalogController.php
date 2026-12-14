<?php
declare(strict_types=1);

namespace BidSquare\Controllers;

use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Services\CatalogValidationException;
use BidSquare\Services\CategoryService;
use BidSquare\Services\ProductImageService;
use BidSquare\Services\ProductListingService;
use BidSquare\Services\SessionManager;
use BidSquare\Support\CatalogFilterLinks;
use BidSquare\Views\View;

final class CatalogController extends BaseController
{
    private $categories;
    private $products;
    private $images;
    private $sessions;

    public function __construct(
        View $views,
        CategoryService $categories,
        ProductListingService $products,
        ProductImageService $images,
        SessionManager $sessions
    ) {
        parent::__construct($views);
        $this->categories = $categories;
        $this->products = $products;
        $this->images = $images;
        $this->sessions = $sessions;
    }

    public function index(Request $request): Response
    {
        return $this->renderListing($request, $request->query(), array('baseUrl' => '/products'));
    }

    public function ajaxSearch(Request $request): Response
    {
        $filters = $request->query();
        try {
            $categories = $this->categories->publicCategories();
            $slug = $filters['slug'] ?? '';
            if ($slug !== '') {
                $current = is_string($slug) ? (array_column($categories, null, 'slug')[$slug] ?? null) : null;
                if (!$current) { throw new CatalogValidationException('Choose an available category.'); }
                $filters['category_id'] = (string) $current['id'];
            }
            $result = $this->products->search($filters);
            $cards = $this->views->partial('catalog/results', array(
                'items' => $result['items'],
                'authUser' => $request->attribute('auth_user'),
                'csrfToken' => $this->sessions->isStarted() ? $this->sessions->csrfToken() : null,
            ));
            $categoryNamesById = array();
            foreach ($categories as $category) {
                $categoryNamesById[(int) $category['id']] = View::categoryName($category['name']);
            }
            $feedTab = isset($filters['tab']) && is_string($filters['tab'])
                && in_array($filters['tab'], array('popular', 'ending', 'new', 'buy-now'), true) ? $filters['tab'] : null;
            $categoryContext = $slug !== '';
            $base = $categoryContext ? '/category' : ($feedTab !== null ? '/feed' : '/products');
            $query = CatalogFilterLinks::query(
                $filters,
                $categoryContext ? array('slug' => $slug) : array(),
                $feedTab
            );
            $chips = CatalogFilterLinks::chips($query, $categoryNamesById, $categoryContext, $base);
            $chipsHtml = $this->views->partial('catalog/filter-chips', array(
                'filterChips' => $chips,
                'clearUrl' => $base . ($categoryContext ? '?' . http_build_query(array('slug' => $slug)) : ($feedTab !== null ? '?' . http_build_query(array('tab' => $feedTab)) : '')) . '#listing-results',
            ));

            return Response::json(array(
                'html' => $cards,
                'total' => (int) $result['total'],
                'page' => (int) $result['page'],
                'page_size' => (int) $result['page_size'],
                'filter_count' => count($chips),
                'filter_chips_html' => $chipsHtml,
                'saved_filters_html' => $this->views->partial('catalog/saved-filters', array('filters' => $filters)),
            ))->withHeader('Cache-Control', 'no-store');
        } catch (CatalogValidationException $exception) {
            return Response::json(array('error' => $exception->getMessage()), 422)
                ->withHeader('Cache-Control', 'no-store');
        }
    }

    /** Feed tabs (popular, ending soon, newest, buy now) reuse the listing engine with preset sort/type. */
    public function feed(Request $request): Response
    {
        $query = $request->query();
        $tabs = array(
            'popular' => array('label' => 'Most popular', 'sort' => 'most_bids', 'type' => ''),
            'ending' => array('label' => 'Ending soon', 'sort' => 'ending_soon', 'type' => 'auction'),
            'new' => array('label' => 'Newest', 'sort' => 'newest', 'type' => ''),
            'buy-now' => array('label' => 'Buy now', 'sort' => 'newest', 'type' => 'fixed'),
        );
        $tab = isset($query['tab']) && is_string($query['tab']) && isset($tabs[$query['tab']]) ? $query['tab'] : 'popular';
        $preset = array('sort' => $tabs[$tab]['sort'], 'type' => $tabs[$tab]['type']);
        $filters = $preset;
        foreach ($query as $key => $value) {
            if (is_string($value) && $key !== 'tab') { $filters[$key] = $value; }
        }
        $feedTabs = array();
        foreach ($tabs as $key => $tab_) { $feedTabs[] = array('key' => $key, 'label' => $tab_['label']); }
        return $this->renderListing($request, $filters, array(
            'baseUrl' => '/feed',
            'title' => 'Feed | BidSquare',
            'pageTitle' => 'Feed',
            'feedTab' => $tab,
            'feedTabs' => $feedTabs,
        ));
    }

    /** Side-by-side comparison of up to four public listings, addressed as /compare?ids=1,2,3[&add=4]. */
    public function compare(Request $request): Response
    {
        $query = $request->query();
        $ids = array();
        $raw = isset($query['ids']) && is_string($query['ids']) ? $query['ids'] : '';
        foreach (explode(',', $raw) as $part) {
            $part = trim($part);
            if (ctype_digit($part) && (int) $part > 0 && !in_array((int) $part, $ids, true)) { $ids[] = (int) $part; }
        }
        $add = isset($query['add']) && is_string($query['add']) && ctype_digit($query['add']) ? (int) $query['add'] : 0;
        if ($add > 0 && !in_array($add, $ids, true)) { $ids[] = $add; }
        $ids = array_slice($ids, 0, 4);
        $products = array();
        foreach ($ids as $id) {
            $row = $this->products->publicProduct($id);
            if ($row !== null) { $products[] = $row; }
        }
        $validIds = array_map(static function (array $p): int { return (int) $p['id']; }, $products);
        $missing = count($ids) - count($products);
        return $this->render('catalog/compare', array(
            'title' => 'Compare listings | BidSquare',
            'authUser' => $request->attribute('auth_user'),
            'csrfToken' => $this->sessions->isStarted() ? $this->sessions->csrfToken() : null,
            'products' => $products,
            'validIds' => $validIds,
            'missing' => $missing,
            'limitReached' => count($validIds) >= 4,
        ));
    }

    /** Category landing page addressed as /category?slug=... (router matches exact paths only). */
    public function category(Request $request): Response
    {
        $query = $request->query();
        $slug = isset($query['slug']) && is_string($query['slug']) ? $query['slug'] : '';
        if (!preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug)) { return $this->notFound($request); }
        $category = null;
        foreach ($this->categories->publicCategories() as $row) {
            if ($row['slug'] === $slug) { $category = $row; break; }
        }
        if ($category === null) { return $this->notFound($request); }
        $filters = $query;
        unset($filters['slug']);
        $filters['category_id'] = (string) $category['id'];
        $children = array();
        foreach ($this->categories->publicCategories() as $row) {
            if ($row['parent_id'] !== null && (int) $row['parent_id'] === (int) $category['id']) { $children[] = $row; }
        }
        $categoryDisplayName = View::categoryName($category['name']);
        return $this->renderListing($request, $filters, array(
            'baseUrl' => '/category',
            'baseQuery' => array('slug' => $slug),
            'title' => $categoryDisplayName . ' | BidSquare',
            'pageTitle' => $categoryDisplayName,
            'category' => $category,
            'children' => $children,
        ));
    }

    public function jewelryWatches(Request $request): Response
    {
        $category = null;
        foreach ($this->categories->publicCategories() as $row) {
            if (\BidSquare\Support\CategoryImage::key($row['name'], $row['slug']) === 'accessories') {
                $category = $row;
                break;
            }
        }
        if ($category === null) {
            return $this->notFound($request);
        }

        $filters = $request->query();
        $filters['category_id'] = (string) $category['id'];
        return $this->renderListing($request, $filters, array(
            'baseUrl' => '/category',
            'baseQuery' => array('slug' => $category['slug']),
            'title' => 'Jewelry & Watches | BidSquare',
            'pageTitle' => 'Jewelry & Watches',
            'category' => $category,
            'children' => array(),
        ));
    }

    private function renderListing(Request $request, array $filters, array $extra): Response
    {
        $base = array_merge(array(
            'baseUrl' => '/products',
            'baseQuery' => array(),
            'title' => 'Marketplace | BidSquare',
            'pageTitle' => 'Marketplace listings',
            'feedTab' => null,
            'feedTabs' => array(),
            'category' => null,
            'children' => array(),
        ), $extra);
        $viewer = array(
            'authUser' => $request->attribute('auth_user'),
            'csrfToken' => $this->sessions->isStarted() ? $this->sessions->csrfToken() : null,
        );
        $base = array_merge($base, $viewer);
        try {
            $result = $this->products->search($filters, true);
            return $this->render('catalog/index', array_merge($base, array(
                'categories' => $this->categories->publicCategories(),
                'filters' => $filters,
                'result' => $result,
            )));
        } catch (CatalogValidationException $exception) {
            return $this->render('catalog/index', array_merge($base, array(
                'categories' => $this->categories->publicCategories(),
                'filters' => $filters,
                'result' => array('items' => array(), 'total' => 0, 'page' => 1, 'page_size' => 12),
                'error' => $exception->getMessage(),
            )), 422);
        }
    }

    public function show(Request $request): Response
    {
        $id = self::queryId($request, 'id');
        $product = $id === null ? null : $this->products->publicProduct($id);
        if ($product === null) { return $this->notFound($request); }
        return $this->render('catalog/show', array(
            'title' => $product['title'] . ' | BidSquare',
            'product' => $product,
            'authUser' => $request->attribute('auth_user'),
            'csrfToken' => $this->sessions->isStarted() ? $this->sessions->csrfToken() : null,
        ));
    }

    public function sellerIndex(Request $request): Response
    {
        $user = self::authUser($request);
        return $this->render('catalog/seller', array(
            'title' => 'Your listings | BidSquare',
            'notice' => $this->sessions->flash('seller_message'),
            'authUser' => $user,
            'csrfToken' => $this->sessions->csrfToken(),
            'products' => $this->products->sellerProducts((int) $user['id']),
        ));
    }

    public function createForm(Request $request, ?string $error = null, array $old = array()): Response
    {
        return $this->render('catalog/form', array(
            'title' => 'Create a listing | BidSquare',
            'authUser' => self::authUser($request),
            'csrfToken' => $this->sessions->csrfToken(),
            'categories' => $this->categories->publicCategories(),
            'product' => self::listingFormValues($old),
            'error' => $error,
            'editing' => false,
        ), $error === null ? 200 : 422);
    }

    public function create(Request $request): Response
    {
        $user = self::authUser($request);
        $form = $request->form();
        try {
            $id = $this->products->create((int) $user['id'], $form);
            if (isset($form['purchase_type']) && $form['purchase_type'] === 'auction') {
                return self::redirect('/auctions/setup?product_id=' . $id);
            }
            $this->sessions->flash('listing_message', 'Draft saved. Add photos and submit the listing for review when ready.');
            return self::redirect('/products/edit?id=' . $id);
        } catch (CatalogValidationException $exception) {
            return $this->createForm($request, $exception->getMessage(), $form);
        }
    }

    public function editForm(Request $request, ?string $error = null, ?int $productId = null, array $old = array()): Response
    {
        $user = self::authUser($request);
        $id = $productId !== null ? $productId : self::queryId($request, 'id');
        $product = $id === null ? null : $this->products->sellerProduct((int) $user['id'], $id);
        if ($product === null) { return $this->notFound($request); }
        $product['images'] = $this->images->sellerImages((int) $user['id'], $id);
        if ($old !== array()) {
            $values = self::listingFormValues($old);
            unset($values['purchase_type']);
            $product = array_merge($product, $values);
        }
        return $this->render('catalog/form', array(
            'title' => 'Edit listing | BidSquare',
            'notice' => $this->sessions->flash('listing_message'),
            'authUser' => $user,
            'uploadsEnabled' => $this->images->storageVerified(),
            'csrfToken' => $this->sessions->csrfToken(),
            'categories' => $this->categories->publicCategories(),
            'product' => $product,
            'error' => $error,
            'editing' => true,
        ), $error === null ? 200 : 422);
    }

    public function update(Request $request): Response
    {
        $user = self::authUser($request);
        $form = $request->form();
        $id = self::formId($form, 'product_id');
        try {
            if ($id === null) { throw new CatalogValidationException('Choose a valid listing.'); }
            $this->products->update((int) $user['id'], $id, $form);
            $this->sessions->flash('listing_message', 'Listing saved.');
            return self::redirect('/products/edit?id=' . $id);
        } catch (CatalogValidationException $exception) {
            return $this->editForm($request, $exception->getMessage(), $id, $form);
        }
    }

    public function submit(Request $request): Response
    {
        $user = self::authUser($request);
        $id = self::formId($request->form(), 'product_id');
        try {
            if ($id === null) { throw new CatalogValidationException('Choose a valid listing.'); }
            $this->products->submit((int) $user['id'], $id);
            $this->sessions->flash('listing_message', 'Listing submitted for review.');
            return self::redirect('/products/edit?id=' . $id);
        } catch (CatalogValidationException $exception) {
            return $this->editForm($request, $exception->getMessage(), $id);
        }
    }

    public function archive(Request $request): Response
    {
        return $this->archiveListing($request, false);
    }

    public function adminArchive(Request $request): Response
    {
        return $this->archiveListing($request, true);
    }

    private function archiveListing(Request $request, bool $admin): Response
    {
        $user = self::authUser($request);
        $id = self::formId($request->form(), 'product_id');
        $wantsJson = stripos((string) $request->header('Accept'), 'application/json') !== false;
        try {
            if ($id === null) { throw new CatalogValidationException('Choose a valid listing.'); }
            if ($admin) {
                $this->products->adminArchive((int) $user['id'], $id, ($request->form()['confirm_archive'] ?? null) === '1');
            } else {
                $this->products->archive((int) $user['id'], $id);
            }
            $message = 'Listing #' . $id . ' archived and removed from the catalog.';
            if ($wantsJson) {
                return Response::json(array('archived' => true, 'id' => $id, 'message' => $message))
                    ->withHeader('Cache-Control', 'no-store');
            }
            $this->sessions->flash($admin ? 'admin_message' : 'seller_message', $message);
            return self::redirect($admin ? '/admin/manage?section=products' : '/seller/products');
        } catch (CatalogValidationException $exception) {
            if ($wantsJson) {
                return Response::json(array('error' => $exception->getMessage()), 422)
                    ->withHeader('Cache-Control', 'no-store');
            }
            return $this->render('marketplace/error', [
                'title' => 'Unable to archive listing', 'message' => $exception->getMessage(),
                'authUser' => $user, 'csrfToken' => $this->sessions->csrfToken(),
            ], 422);
        }
    }

    public function uploadImage(Request $request): Response
    {
        return $this->changeImage($request, false, true);
    }

    public function removeImage(Request $request): Response
    {
        return $this->changeImage($request, false, false);
    }

    public function adminUploadImage(Request $request): Response
    {
        return $this->changeImage($request, true, true);
    }

    public function adminRemoveImage(Request $request): Response
    {
        return $this->changeImage($request, true, false);
    }

    private function changeImage(Request $request, bool $admin, bool $upload): Response
    {
        $actorId = (int) self::authUser($request)['id'];
        $id = self::formId($request->form(), 'product_id');
        if (!$id) { return $this->notFound($request); }
        try {
            if ($upload) {
                $file = $request->files()['image'] ?? null;
                $this->images->upload($actorId, $id, is_array($file) ? $file : [], $admin);
            } else {
                $imageId = self::formId($request->form(), 'image_id');
                if (!$imageId) { throw new CatalogValidationException('Choose a valid image.'); }
                $this->images->remove($actorId, $id, $imageId, $admin);
            }
            $this->sessions->flash('listing_message', $upload ? 'Product image uploaded.' : 'Product image removed.');
            return self::redirect(($admin ? '/admin' : '') . '/products/edit?id=' . $id);
        } catch (CatalogValidationException $error) {
            return $admin ? $this->adminEditForm($request, $error->getMessage(), $id)
                : $this->editForm($request, $error->getMessage(), $id);
        }
    }

    public function adminImage(Request $request): Response
    {
        $id = self::queryId($request, 'id');
        $image = $id ? $this->images->adminImage((int) self::authUser($request)['id'], $id) : null;
        return $this->imageResponse($image, false);
    }

    public function image(Request $request): Response
    {
        $id = self::queryId($request, 'id');
        $image = $id === null ? null : $this->images->publicImage($id);
        if ($image !== null && ($request->query()['size'] ?? null) === 'card') {
            $image = \BidSquare\Services\ProductThumbnail::render($image);
        }
        return $this->imageResponse($image);
    }

    public function imagePreview(Request $request): Response
    {
        $user = self::authUser($request);
        $id = self::queryId($request, 'id');
        $image = $id === null ? null : $this->images->sellerImage((int) $user['id'], $id);
        return $this->imageResponse($image, false);
    }

    public function moderationImage(Request $request): Response
    {
        $user = self::authUser($request);
        $id = self::queryId($request, 'id');
        $image = $id === null ? null : $this->images->moderationImage((int) $user['id'], $id);
        return $this->imageResponse($image, false)->withHeader('Cache-Control', 'private, no-store');
    }

    private function imageResponse(?array $image, bool $public = true): Response
    {
        if ($image === null) { return new Response('Not found.', 404, array('Cache-Control' => 'no-store')); }
        $extension = $image['mime_type'] === 'image/jpeg' ? 'jpg' : ($image['mime_type'] === 'image/png' ? 'png' : 'webp');
        return new Response($image['contents'], 200, array(
            'Content-Type' => $image['mime_type'],
            'Content-Length' => (string) strlen($image['contents']),
            'Content-Disposition' => 'inline; filename="product-image.' . $extension . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => $public ? 'public, max-age=300' : 'private, no-store',
        ));
    }

    public function moderation(Request $request, ?string $error = null, ?int $errorProductId = null, string $oldNote = ''): Response
    {
        $user = self::authUser($request);
        return $this->render('catalog/moderation', array(
            'title' => 'Listing review | BidSquare',
            'notice' => $this->sessions->flash('moderation_message'),
            'error' => $error,
            'errorProductId' => $errorProductId,
            'oldNote' => $oldNote,
            'authUser' => $user,
            'csrfToken' => $this->sessions->csrfToken(),
            'products' => $this->products->pendingReview((int) $user['id']),
        ), $error === null ? 200 : 422);
    }

    public function adminCreateForm(Request $request, ?string $error = null, array $old = []): Response
    {
        $user = self::authUser($request);
        return $this->render('catalog/form', [
            'title' => 'Create listing | Administration',
            'authUser' => $user,
            'csrfToken' => $this->sessions->csrfToken(),
            'categories' => $this->categories->publicCategories(),
            'product' => self::listingFormValues($old),
            'sellers' => $this->products->activeSellers((int) $user['id']),
            'sellerId' => self::formId($old, 'seller_id') ?? self::queryId($request, 'seller_id'),
            'error' => $error, 'editing' => false, 'adminEditing' => true,
        ], $error === null ? 200 : 422);
    }

    public function adminCreate(Request $request): Response
    {
        $form = $request->form();
        $sellerId = self::formId($form, 'seller_id');
        try {
            if (!$sellerId) { throw new CatalogValidationException('Choose an active seller.'); }
            $id = $this->products->adminCreate((int) self::authUser($request)['id'], $sellerId, $form);
            $this->sessions->flash('listing_message', $form['purchase_type'] === 'auction'
                ? 'Auction draft created. The seller can now schedule it and submit it for review.'
                : 'Listing created and sent for review. You can add photos before approval.');
            return self::redirect('/admin/products/edit?id=' . $id);
        } catch (CatalogValidationException $error) {
            return $this->adminCreateForm($request, $error->getMessage(), $form);
        }
    }

    public function adminEditForm(Request $request, ?string $error = null, ?int $productId = null, array $old = array()): Response
    {
        $user = self::authUser($request);
        $id = $productId !== null ? $productId : self::queryId($request, 'id');
        $product = $id === null ? null : $this->products->adminProduct((int) $user['id'], $id);
        if ($product === null) { return $this->notFound($request); }
        $product['images'] = $this->images->adminImages((int) $user['id'], $id);
        if ($old !== array()) {
            $values = self::listingFormValues($old);
            unset($values['purchase_type']);
            $product = array_merge($product, $values);
        }
        return $this->render('catalog/form', array(
            'title' => 'Edit listing | Administration',
            'notice' => $this->sessions->flash('listing_message'),
            'authUser' => $user,
            'csrfToken' => $this->sessions->csrfToken(),
            'categories' => $this->categories->publicCategories(),
            'product' => $product,
            'error' => $error,
            'editing' => true,
            'adminEditing' => true,
            'uploadsEnabled' => $this->images->storageVerified(),
        ), $error === null ? 200 : 422);
    }

    public function adminUpdate(Request $request): Response
    {
        $user = self::authUser($request);
        $form = $request->form();
        $id = self::formId($form, 'product_id');
        try {
            if ($id === null) { throw new CatalogValidationException('Choose a valid listing.'); }
            $this->products->adminUpdate((int) $user['id'], $id, $form);
            $this->sessions->flash('admin_message', 'Listing #' . $id . ' saved and sent for review.');
            return self::redirect('/admin/manage?section=products');
        } catch (CatalogValidationException $exception) {
            return $this->adminEditForm($request, $exception->getMessage(), $id, $form);
        }
    }

    public function review(Request $request): Response
    {
        $user = self::authUser($request);
        $form = $request->form();
        $id = self::formId($form, 'product_id');
        $decision = isset($form['decision']) && is_string($form['decision']) ? $form['decision'] : '';
        $note = isset($form['note']) && is_string($form['note']) ? $form['note'] : '';
        try {
            if ($id === null) { throw new CatalogValidationException('Choose a valid listing.'); }
            $this->products->moderate((int) $user['id'], $id, $decision, $note);
            $this->sessions->flash('moderation_message', 'Listing #' . $id . ($decision === 'approve' ? ' approved.' : ' rejected.'));
            return self::redirect('/admin/products');
        } catch (CatalogValidationException $exception) {
            return $this->moderation($request, $exception->getMessage(), $id, $note);
        }
    }

    public function categories(Request $request, ?string $error = null, array $oldCreate = array(), ?int $oldUpdateId = null, array $oldUpdate = array()): Response
    {
        $user = self::authUser($request);
        return $this->render('catalog/categories', array(
            'title' => 'Category management | BidSquare',
            'authUser' => $user,
            'csrfToken' => $this->sessions->csrfToken(),
            'categories' => $this->categories->allForAdmin((int) $user['id']),
            'error' => $error,
            'oldCreate' => $oldCreate,
            'oldUpdateId' => $oldUpdateId,
            'oldUpdate' => $oldUpdate,
        ), $error === null ? 200 : 422);
    }

    public function createCategory(Request $request): Response
    {
        $user = self::authUser($request);
        $form = $request->form();
        try {
            $this->categories->create((int) $user['id'], $form);
            return self::redirect('/admin/categories');
        } catch (CatalogValidationException $exception) {
            return $this->categoryError($request, $exception->getMessage(), $form);
        }
    }

    public function updateCategory(Request $request): Response
    {
        $user = self::authUser($request);
        $form = $request->form();
        $id = self::formId($form, 'category_id');
        try {
            if ($id === null) { throw new CatalogValidationException('Choose a valid category.'); }
            $this->categories->update((int) $user['id'], $id, $form);
            return self::redirect('/admin/categories');
        } catch (CatalogValidationException $exception) {
            return $this->categoryError($request, $exception->getMessage(), array(), $id, $form);
        }
    }

    public function toggleCategory(Request $request): Response
    {
        $user = self::authUser($request);
        $form = $request->form();
        $id = self::formId($form, 'category_id');
        try {
            if ($id === null) { throw new CatalogValidationException('Choose a valid category.'); }
            if (!isset($form['active']) || !is_string($form['active']) || !in_array($form['active'], array('0', '1'), true)) {
                throw new CatalogValidationException('Choose a valid category status.');
            }
            $this->categories->setActive((int) $user['id'], $id, $form['active'] === '1');
            return self::redirect('/admin/categories');
        } catch (CatalogValidationException $exception) {
            return $this->categoryError($request, $exception->getMessage());
        }
    }

    private function categoryError(Request $request, string $message, array $oldCreate = array(), ?int $oldUpdateId = null, array $oldUpdate = array()): Response
    {
        if ($this->views === null || $this->categories === null || $this->sessions === null) {
            return Response::html(View::escape($message), 422)->withHeader('Cache-Control', 'no-store');
        }
        return $this->categories($request, $message, $oldCreate, $oldUpdateId, $oldUpdate);
    }

    /** Keep editable text after validation without trusting submitted state or ownership. */
    private static function listingFormValues(array $input): array
    {
        $values = array();
        foreach (array('title', 'category_id', 'condition_label', 'delivery_option', 'description', 'price', 'stock_on_hand', 'purchase_type') as $key) {
            if (isset($input[$key]) && is_string($input[$key])) { $values[$key] = $input[$key]; }
        }
        $values['attributes'] = array();
        foreach (array_keys(\BidSquare\Support\ProductAttributes::labels()) as $key) {
            if (isset($input['attr_' . $key]) && is_string($input['attr_' . $key])) {
                $values['attributes'][$key] = $input['attr_' . $key];
            }
        }
        return $values;
    }

    private static function authUser(Request $request): array
    {
        $user = $request->attribute('auth_user');
        return is_array($user) && isset($user['id']) ? $user : array('id' => 0);
    }

    private static function queryId(Request $request, string $key): ?int
    {
        $query = $request->query();
        return isset($query[$key]) && is_string($query[$key]) && ctype_digit($query[$key]) && (int) $query[$key] > 0
            ? (int) $query[$key] : null;
    }

    private static function formId(array $form, string $key): ?int
    {
        return isset($form[$key]) && is_string($form[$key]) && ctype_digit($form[$key]) && (int) $form[$key] > 0
            ? (int) $form[$key] : null;
    }

    private function notFound(Request $request): Response
    {
        return $this->render('errors/404', array(
            'title' => 'Page not found',
            'authUser' => $request->attribute('auth_user'),
            'csrfToken' => $this->sessions !== null && $this->sessions->isStarted() ? $this->sessions->csrfToken() : null,
        ), 404);
    }

    private static function redirect(string $path): Response
    {
        return new Response('', 303, array('Location' => $path, 'Cache-Control' => 'no-store'));
    }
}
