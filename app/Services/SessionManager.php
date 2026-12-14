<?php
declare(strict_types=1);

namespace BidSquare\Services;

use BidSquare\Database\Database;
use RuntimeException;

final class SessionManager
{
    private $database;
    private $started;

    public function __construct(Database $database)
    {
        $this->database = $database;
        $this->started = false;
    }

    public function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $this->started = true;
            $this->ensureCsrfToken();
            return;
        }
        if (session_status() !== PHP_SESSION_NONE || headers_sent()) {
            throw new RuntimeException('Secure session could not be started.');
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Lax');
        ini_set('session.gc_maxlifetime', '1800');
        session_name('BIDSQUARESID');
        $secure = $this->isHttps();
        session_set_cookie_params(array(
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ));
        $handler = new DatabaseSessionHandler($this->database);
        if (!session_set_save_handler($handler, true) || !session_start()) {
            throw new RuntimeException('Secure session could not be started.');
        }
        $this->started = true;
        $this->ensureCsrfToken();
    }

    public function isStarted(): bool
    {
        return $this->started && session_status() === PHP_SESSION_ACTIVE;
    }

    public function csrfToken(): string
    {
        $this->requireStarted();
        $this->ensureCsrfToken();
        return (string) $_SESSION['csrf_token'];
    }

    public function authenticate(int $userId, int $authVersion): void
    {
        $this->requireStarted();
        $previousUserId = $this->userId();
        $cart = $previousUserId === null || $previousUserId === $userId ? $this->cartQuantities() : array();
        if (!session_regenerate_id(true)) {
            throw new RuntimeException('Session identifier could not be renewed.');
        }
        $_SESSION = array(
            'user_id' => $userId,
            'auth_version' => $authVersion,
            'csrf_token' => bin2hex(random_bytes(32)),
            'authenticated_at' => time(),
        );
        if ($cart) { $_SESSION['cart_quantities'] = $cart; }
    }

    public function rotateAfterInvalidation(): void
    {
        $this->requireStarted();
        if (!session_regenerate_id(true)) {
            throw new RuntimeException('Session identifier could not be renewed.');
        }
        $_SESSION = array('csrf_token' => bin2hex(random_bytes(32)));
    }

    public function userId(): ?int
    {
        $this->requireStarted();
        return isset($_SESSION['user_id']) && is_numeric($_SESSION['user_id']) && (int) $_SESSION['user_id'] > 0
            ? (int) $_SESSION['user_id']
            : null;
    }

    public function authVersion(): ?int
    {
        $this->requireStarted();
        return isset($_SESSION['auth_version']) ? (int) $_SESSION['auth_version'] : null;
    }

    /** Only canonical IDs and quantities belong in the session; catalog details are refreshed separately. */
    public function cartQuantities(): array
    {
        $this->requireStarted();
        $quantities = $_SESSION['cart_quantities'] ?? array();
        if (!is_array($quantities)) {
            unset($_SESSION['cart_quantities']);
            return array();
        }
        try {
            $quantities = self::validatedCartQuantities($quantities);
        } catch (CatalogValidationException $exception) {
            unset($_SESSION['cart_quantities']);
            return array();
        }
        return $quantities;
    }

    public function replaceCartQuantities(array $quantities): void
    {
        $this->requireStarted();
        $quantities = self::validatedCartQuantities($quantities);
        if (!$quantities) { unset($_SESSION['cart_quantities']); }
        else { $_SESSION['cart_quantities'] = $quantities; }
    }

    private static function validatedCartQuantities(array $quantities): array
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

    public function flash(string $key, ?string $value = null): ?string
    {
        $this->requireStarted();
        if ($value !== null) {
            $_SESSION['_flash'][$key] = $value;
            return null;
        }
        if (!isset($_SESSION['_flash'][$key])) {
            return null;
        }
        $message = (string) $_SESSION['_flash'][$key];
        unset($_SESSION['_flash'][$key]);
        return $message;
    }

    public function logout(): string
    {
        $this->requireStarted();
        $cookieName = session_name();
        $secure = $this->isHttps();
        $_SESSION = array();
        session_destroy();
        $this->started = false;
        $cookie = $cookieName . '=; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; Path=/; HttpOnly; SameSite=Lax';
        if ($secure) { $cookie .= '; Secure'; }
        return $cookie;
    }

    private function ensureCsrfToken(): void
    {
        if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])
            || !preg_match('/\A[a-f0-9]{64}\z/', $_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
    }

    private function requireStarted(): void
    {
        if (!$this->isStarted()) {
            throw new RuntimeException('Session is not active.');
        }
    }

    private function isHttps(): bool
    {
        return (isset($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off' && $_SERVER['HTTPS'] !== '')
            || (isset($_SERVER['SERVER_PORT']) && (string) $_SERVER['SERVER_PORT'] === '443');
    }
}
