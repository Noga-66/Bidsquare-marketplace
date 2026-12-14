<?php
declare(strict_types=1);

namespace BidSquare\Views;

use RuntimeException;
use Throwable;
use BidSquare\Config\AppConfig;
use BidSquare\Services\PaymentAvailability;

final class View
{
    private $root;
    private $layout;
    private $payments;

    public function __construct(string $root, string $layout = 'layouts/main', ?PaymentAvailability $payments = null)
    {
        $this->root = rtrim($root, DIRECTORY_SEPARATOR);
        $this->layout = $layout;
        $this->payments = $payments ?? new PaymentAvailability(AppConfig::fromEnvironment());
    }

    public function render(string $template, array $data = array()): string
    {
        $data['title'] = isset($data['title']) ? $data['title'] : 'BidSquare';
        $content = $this->renderFile($template, $data);
        $layoutData = $data;
        $layoutData['content'] = $content;
        return $this->renderFile($this->layout, $layoutData);
    }

    public function partial(string $template, array $data = array()): string
    {
        return $this->renderFile($template, $data);
    }

    private function renderFile(string $template, array $data): string
    {
        if (!preg_match('/\A[A-Za-z0-9_\/-]+\z/', $template)) {
            throw new RuntimeException('Invalid view name.');
        }
        $file = $this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $template) . '.php';
        if (!is_file($file)) {
            throw new RuntimeException('View template is unavailable.');
        }

        // Runtime policy always wins over any view data or request-derived values.
        $data['paymentsAvailable'] = $this->payments->simulationEnabled();
        $data['paymentUnavailableMessage'] = PaymentAvailability::UNAVAILABLE_MESSAGE;
        extract($data, EXTR_SKIP);
        ob_start();
        try {
            require $file;
            return (string) ob_get_clean();
        } catch (Throwable $exception) {
            ob_end_clean();
            throw $exception;
        }
    }

    public static function escape($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function categoryName($value): string
    {
        $name = trim((string) $value);
        if (stripos($name, 'Demo ') === 0) {
            $name = trim(substr($name, 5));
        }
        return $name === '' ? 'Uncategorized' : $name;
    }
}
