# MikroLink Documentation

## Installation

Install with Composer using `composer require afaztech/mikrolink`. Load `vendor/autoload.php` and import `MikrotikApi\MikroLink`. PHP 8.0 or newer on a 64-bit platform is required. The library is synchronous and uses PSR-3 for optional logging.

## Configuration

```php
$router = new MikroLink(5, 3, 1);
```

| Parameter | Default | Description |
| --- | --- | --- |
| timeout | 1 | Connection and stream timeout in seconds |
| attempts | 3 | Maximum connection attempts |
| delay | 0 | Delay between failed attempts in seconds |
| logger | null | Optional PSR-3 LoggerInterface; defaults to NullLogger |

Timeout and attempts must be positive; delay cannot be negative.

## Logging

The client accepts any `Psr\Log\LoggerInterface` implementation. If none is supplied, it uses `Psr\Log\NullLogger`. It does not create files or print logs itself.

```php
$router = new MikroLink(timeout: 5, logger: $logger);
```

For example, configure Monolog or your framework's logger in your application and inject it. Monolog is not a required dependency of MikroLink. Log messages report connection events and byte counts, not command payloads or passwords. Failed connection attempts log a generic message; the public error fields can contain transport diagnostics and should be handled carefully.

### Migrating from EasyLog

The first three constructor parameters are unchanged. Replace the former fourth and fifth arguments (`logFile`, `printLog`) with a configured PSR-3 logger as the fourth argument, or use the named `logger` parameter. Without a logger, logging is disabled.

## Connecting

```php
$connected = $router->connect($host, $username, $password, 8729, true);
```

The signature is `connect(string $ip, string $username, string $password, int $port, bool $ssl = false, bool $verifyPeer = true)`. It returns a boolean. Hostnames, IPv4 and IPv6 addresses are supported. Typical RouterOS ports are 8728 (TCP) and 8729 (TLS). The service must be enabled and reachable.

TLS verifies the peer certificate and hostname by default. Use a trusted certificate matching the hostname and configure the PHP trust store if necessary. The sixth argument can disable verification for an isolated test environment; this is unsafe for production. Plain TCP does not encrypt credentials or data.

The client attempts modern login and supports the legacy challenge response when the router returns a challenge.

## Commands

```php
$resources = $router->exec('/system/resource/print');
$interfaces = $router->exec('/interface/print', [
    '.proplist' => '.id,name,running',
]);
$ethernet = $router->exec('/interface/print', [
    '?type' => 'ether',
]);
```

`exec(string $command, ?array $params = null)` writes a command and waits for the reply. Ordinary parameter keys become attribute words; keys prefixed with `?` become equality query words. The legacy `~` prefix is passed using the existing library convention and is not a general RouterOS regex interface. Use native API command paths rather than terminal shell syntax. Newline-containing command arguments are rejected.

## Responses

Record replies (`!re`) become arrays of associative arrays with string values. A successful reply without records usually returns an empty array. A standalone `=ret=...` may return a string. Router errors appear under `!trap` or `!fatal`; check these before treating a reply as successful.

```php
$result = $router->exec('/interface/print');
if (is_array($result) && (isset($result['!trap']) || isset($result['!fatal']))) {
    throw new RuntimeException('RouterOS reported an API error.');
}
```

Socket failures, incomplete responses and commands sent without a connection throw RuntimeException. Invalid connection settings or command arguments may throw InvalidArgumentException. Reconnect before issuing further commands after a transport failure. Do not blindly retry commands that change router configuration: they may already have executed.

## Low-level API

| Method | Purpose |
| --- | --- |
| write(string $command, bool/int $param2 = true) | Write words; true ends a sentence, false leaves it open, integer adds a tag and ends the sentence |
| read(bool $parse = true) | Read until a terminal reply; false returns raw words |
| encodeLength($length) | Encode a RouterOS binary word length |
| parseResponse($response) | Convert raw response words to the legacy result format |
| disconnect() | Close the stream and reset connection state |

Low-level writes support newline-separated words for compatibility. Use them only with trusted, correctly framed input. The client does not multiplex concurrent commands or expose a streaming subscription interface.

## Security

- Use a dedicated API account with only the permissions needed.
- Restrict API access to trusted management hosts using RouterOS service and firewall settings.
- Prefer verified TLS; do not expose plaintext API connections publicly.
- Store credentials outside source control and protect log files.
- Older versions logged command payloads including credentials. Review existing logs, restrict access and rotate potentially exposed passwords.

## Troubleshooting

- Connection refused: check service status, configured port and firewall rules.
- TLS failure: check certificate trust, hostname and OpenSSL availability.
- Login failure: check credentials and API permissions.
- Timeout or EOF: check connectivity and increase the stream timeout if appropriate.
- Router trap: inspect the returned error message and verify the command path and arguments.

## Development

```bash
git clone https://github.com/AfazTech/MikroLink.git
cd MikroLink
composer install
php -l src/MikroLink.php
composer test
```

The PHPUnit unit suite uses an in-memory transport and PSR-3 logger mocks. It covers framing, response parsing, login, retries, TLS configuration, validation, and error paths without opening a network connection. It does not verify live RouterOS or TLS handshakes.

## License

[MIT](LICENSE).
