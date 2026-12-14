<?php
declare(strict_types=1);

namespace BidSquare\Http;

use InvalidArgumentException;

final class Request
{
    private $method;
    private $path;
    private $query;
    private $form;
    private $headers;
    private $body;
    private $attributes;
    private $files;

    public function __construct(
        string $method,
        string $path,
        array $query = array(),
        array $form = array(),
        array $headers = array(),
        string $body = '',
        array $attributes = array(),
        array $files = array()
    ) {
        $this->method = strtoupper($method);
        $this->path = self::normalizePath($path);
        $this->query = $query;
        $this->form = $form;
        $this->headers = $headers;
        $this->body = $body;
        $this->attributes = $attributes;
        $this->files = $files;
    }

    public static function fromGlobals(
        int $maxBodyBytes = 1048576,
        ?string $requestId = null,
        int $maxUploadRequestBytes = 6291456
    ): self
    {
        if ($maxBodyBytes < 1 || $maxUploadRequestBytes < 5000000) {
            throw new InvalidArgumentException('Maximum request body size must be positive.');
        }
        $requestId = $requestId !== null ? $requestId : bin2hex(random_bytes(12));
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/';
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path)) {
            $path = '/';
        }

        $headers = array();
        if (function_exists('getallheaders')) {
            $providedHeaders = getallheaders();
            if (is_array($providedHeaders)) {
                $headers = $providedHeaders;
            }
        }

        $contentLength = isset($_SERVER['CONTENT_LENGTH']) ? (string) $_SERVER['CONTENT_LENGTH'] : null;
        $contentType = isset($_SERVER['CONTENT_TYPE']) ? (string) $_SERVER['CONTENT_TYPE'] : '';
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
        $isMultipart = strtolower(trim(explode(';', $contentType, 2)[0])) === 'multipart/form-data';
        $bodyLimit = $isMultipart && $method === 'POST'
            && in_array(self::normalizePath($path), ['/products/images/add', '/admin/products/images/add'], true)
            ? $maxUploadRequestBytes : $maxBodyBytes;
        if ($isMultipart) {
            // PHP may have consumed multipart bytes into POST/FILES before this code runs.
            // Fail closed when framing cannot be checked instead of trusting an empty input stream.
            $hasTransferEncoding = !empty($_SERVER['HTTP_TRANSFER_ENCODING']);
            foreach ($headers as $name => $value) {
                if (strcasecmp((string) $name, 'Transfer-Encoding') === 0 && is_scalar($value) && trim((string) $value) !== '') {
                    $hasTransferEncoding = true;
                }
            }
            if ($contentLength === null || !preg_match('/\A[0-9]+\z/', $contentLength)
                || (float) $contentLength < 1 || (float) $contentLength > $bodyLimit || $hasTransferEncoding) {
                throw new RequestBodyTooLargeException($requestId);
            }
        }
        $input = fopen('php://input', 'rb');
        try {
            $body = self::readBoundedBody($input, $contentLength, $bodyLimit, $requestId);
        } finally {
            if (is_resource($input)) { fclose($input); }
        }

        return new self(
            $method,
            $path,
            is_array($_GET) ? $_GET : array(),
            is_array($_POST) ? $_POST : array(),
            $headers,
            $body,
            array(
                'request_id' => $requestId,
                'remote_address' => isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '',
            ),
            is_array($_FILES) ? $_FILES : array()
        );
    }

    /** Read at most limit + 1 bytes, so absent or false Content-Length cannot cause unbounded buffering. */
    public static function readBoundedBody($stream, ?string $contentLength, int $limit, string $requestId): string
    {
        if (!is_resource($stream) || $limit < 1) {
            throw new InvalidArgumentException('Invalid request body stream or size limit.');
        }
        if ($contentLength !== null && preg_match('/\A[0-9]+\z/', $contentLength) && (float) $contentLength > $limit) {
            throw new RequestBodyTooLargeException($requestId);
        }

        $body = '';
        while (!feof($stream) && strlen($body) <= $limit) {
            $remaining = ($limit + 1) - strlen($body);
            $chunk = fread($stream, min(8192, $remaining));
            if ($chunk === false) {
                throw new InvalidArgumentException('Unable to read request body.');
            }
            if ($chunk === '') {
                break;
            }
            $body .= $chunk;
        }
        if (strlen($body) > $limit) {
            throw new RequestBodyTooLargeException($requestId);
        }
        return $body;
    }

    public static function normalizePath(string $path): string
    {
        if ($path === '' || $path[0] !== '/' || preg_match('/[\x00-\x20\\\\]/', $path)) {
            return '';
        }
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        return $path === '' ? '/' : $path;
    }

    public function method(): string { return $this->method; }
    public function path(): string { return $this->path; }
    public function remoteAddress(): string { return (string) $this->attribute('remote_address', ''); }
    public function query(): array { return $this->query; }
    public function form(): array { return $this->form; }
    public function body(): string { return $this->body; }
    public function files(): array { return $this->files; }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0 && is_scalar($value)) {
                return (string) $value;
            }
        }
        return null;
    }

    public function attribute(string $name, $default = null)
    {
        return array_key_exists($name, $this->attributes) ? $this->attributes[$name] : $default;
    }

    public function withAttribute(string $name, $value): self
    {
        $attributes = $this->attributes;
        $attributes[$name] = $value;
        return new self($this->method, $this->path, $this->query, $this->form, $this->headers, $this->body, $attributes, $this->files);
    }
}
