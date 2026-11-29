<?php
namespace EasyLog {
    class Logger {
        public function __construct(...$args) {}
        public function debug($message) {}
        public function error($message) {}
    }
}
namespace {
    require __DIR__ . '/../src/MikroLink.php';
    $api = new \MikrotikApi\MikroLink();
    function check($condition, $message) {
        if (!$condition) { throw new \RuntimeException($message); }
    }
    check($api->parseResponse(['!re', '=name=a=b', '=empty=', '!done']) === [['name'=>'a=b', 'empty'=>'']], 'attribute parsing');
    check($api->parseResponse(['!done', '=ret=*1']) === '*1', 'return value');
    check($api->parseResponse(['!trap', '=message=denied', '!done']) === ['!trap'=>['message'=>'denied']], 'trap parsing');
    check($api->encodeLength(128) === "\x80\x80", 'word length');
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $api->socket = $pair[0];
    $api->connected = true;
    $api->write('/test');
    check(fread($pair[1], 7) === "\x05/test\x00", 'write framing');
    fwrite($pair[1], "\x05!done\x00");
    check($api->read() === [], 'done reply');
    fclose($pair[1]);
    try { $api->read(); throw new \LogicException('Expected EOF'); }
    catch (\RuntimeException $e) { check(!$api->connected, 'EOF disconnect'); }
    echo "Protocol checks passed.\n";
}
