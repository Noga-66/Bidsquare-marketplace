<?php
declare(strict_types=1);

namespace BidSquare\Http;

use InvalidArgumentException;

final class Response
{
    private $status;
    private $headers;
    private $body;

    public function __construct(string $body = '', int $status = 200, array $headers = array())
    {
        if ($status < 100 || $status > 599) {
            throw new InvalidArgumentException('Invalid HTTP response status.');
        }
        $this->status = $status;
        $this->headers = array();
        $this->body = $body;
        foreach ($headers as $name => $value) {
            $this->validateHeader((string) $name, (string) $value);
            $this->headers[(string) $name] = (string) $value;
        }
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($body, $status, array('Content-Type' => 'text/html; charset=UTF-8'));
    }

    public static function json(array $data, int $status = 200): self
    {
        $body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
        if ($body === false) {
            $body = '{"status":"error"}';
            $status = 500;
        }
        return new self($body, $status, array('Content-Type' => 'application/json; charset=UTF-8'));
    }

    public function withHeader(string $name, string $value): self
    {
        $this->validateHeader($name, $value);
        $headers = $this->headers;
        $headers[$name] = $value;
        return new self($this->body, $this->status, $headers);
    }

    private function validateHeader(string $name, string $value): void
    {
        if (!preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', $name) || preg_match('/[\r\n]/', $value)) {
            throw new InvalidArgumentException('Invalid HTTP response header.');
        }
    }

    public function status(): int { return $this->status; }
    public function headers(): array { return $this->headers; }
    public function body(): string { return $this->body; }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value, true);
            }
        }
        echo $this->body;
    }
}
