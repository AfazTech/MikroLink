<?php
declare(strict_types=1);

namespace EasyLog {
    final class Logger
    {
        public static array $messages = [];
        public function __construct(...$args) {}
        public function debug($message): void { self::$messages[] = $message; }
        public function error($message): void { self::$messages[] = $message; }
    }
}

namespace MikroLinkTests {
    final class FakeTransport
    {
        public static array $connections = [];
        public static array $opened = [];
        public static array $sleeps = [];
        public static array $streams = [];
        public static string $written = '';
        public static int $readChunk = 8192;
        public static int $writeChunk = 8192;
        public static bool $writeFailure = false;
        public static bool $timeout = false;

        public static function reset(): void
        {
            foreach (self::$streams as $stream) {
                if (is_resource($stream)) { fclose($stream); }
            }
            self::$connections = self::$opened = self::$sleeps = self::$streams = [];
            self::$written = '';
            self::$readChunk = self::$writeChunk = 8192;
            self::$writeFailure = self::$timeout = false;
            \EasyLog\Logger::$messages = [];
        }

        public static function stream(string $input)
        {
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $input);
            rewind($stream);
            self::$streams[] = $stream;
            return $stream;
        }

        public static function sentence(string ...$words): string
        {
            $data = '';
            foreach ($words as $word) {
                $size = strlen($word);
                if ($size >= 128) { throw new \LogicException('Fixture word too long'); }
                $data .= chr($size) . $word;
            }
            return $data . "\x00";
        }
    }
}

namespace MikrotikApi {
    use MikroLinkTests\FakeTransport as Fake;

    function stream_socket_client($address, &$errno, &$error, $timeout, $flags, $context)
    {
        Fake::$opened[] = [$address, $timeout, stream_context_get_options($context)];
        $input = array_shift(Fake::$connections);
        if ($input === null) {
            $errno = 111;
            $error = 'Connection refused';
            return false;
        }
        $errno = 0;
        $error = '';
        return Fake::stream($input);
    }

    function stream_set_timeout($stream, $seconds): bool { return true; }
    function sleep($seconds): int { Fake::$sleeps[] = $seconds; return 0; }

    function fread($stream, $length)
    {
        return \fread($stream, min($length, Fake::$readChunk));
    }

    function fwrite($stream, $data)
    {
        if (Fake::$writeFailure) { return false; }
        $chunk = substr($data, 0, Fake::$writeChunk);
        Fake::$written .= $chunk;
        return strlen($chunk);
    }

    function stream_get_meta_data($stream): array
    {
        $status = \stream_get_meta_data($stream);
        $status['timed_out'] = Fake::$timeout;
        $status['eof'] = feof($stream);
        return $status;
    }
}
