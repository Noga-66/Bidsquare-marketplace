<?php
declare(strict_types=1);

namespace BidSquare\Controllers;

use BidSquare\Http\Request;
use BidSquare\Http\Response;
use BidSquare\Services\CategoryService;
use BidSquare\Services\CommunityService;
use BidSquare\Services\ProductListingService;
use BidSquare\Services\SessionManager;
use BidSquare\Views\View;

final class HomeController extends BaseController
{
    private $listings;
    private $categories;
    private $sessions;
    private $community;

    public function __construct(View $views, ProductListingService $listings, CategoryService $categories, SessionManager $sessions, CommunityService $community)
    {
        parent::__construct($views);
        $this->listings = $listings;
        $this->categories = $categories;
        $this->sessions = $sessions;
        $this->community = $community;
    }

    public function index(Request $request): Response
    {
        return $this->render('home', $this->listings->homeSections() + array(
            'title' => 'BidSquare | Marketplace & Auctions',
            'categories' => $this->categories->publicCategories(),
            'recentReviews' => $this->community->recentPublicReviews(),
            'authUser' => $request->attribute('auth_user'),
            'csrfToken' => $this->sessions->isStarted() ? $this->sessions->csrfToken() : null,
        ));
    }

    public function help(Request $request): Response
    {
        return $this->render('help', array(
            'title' => 'Help | BidSquare',
            'authUser' => $request->attribute('auth_user'),
            'csrfToken' => $this->sessions->isStarted() ? $this->sessions->csrfToken() : null,
        ));
    }
}
