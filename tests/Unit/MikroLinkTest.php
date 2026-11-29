<?php
declare(strict_types=1);

namespace MikroLinkTests;

use InvalidArgumentException;
use MikrotikApi\MikroLink;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

final class MikroLinkTest extends TestCase
{
    protected function setUp(): void { FakeTransport::reset(); }
    protected function tearDown(): void { FakeTransport::reset(); }

    private function connected(string $input = ''): MikroLink
    {
        $api = new MikroLink();
        $api->socket = FakeTransport::stream($input);
        $api->connected = true;
        return $api;
    }

    public function testConstructorDefaultsAndCustomSettings(): void
    {
        $api = new MikroLink();
        self::assertSame([1, 3, 0, false], [$api->timeout, $api->attempts, $api->delay, $api->connected]);
        $api = new MikroLink(7, 2, 4);
        self::assertSame([7, 2, 4], [$api->timeout, $api->attempts, $api->delay]);
    }

    public function testDefaultLoggerIsNullLogger(): void
    {
        $api = new MikroLink();
        $property = new \ReflectionProperty(MikroLink::class, 'logger');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        self::assertInstanceOf(NullLogger::class, $property->getValue($api));
    }

    public function testInjectedLoggerReceivesSafeFailureMessage(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('RouterOS API connection or authentication failed.');
        $api = new MikroLink(attempts: 1, logger: $logger);
        self::assertFalse($api->connect('router', 'user', 'secret', 8728));
    }

    public function testAllEncodingBoundaries(): void
    {
        $api = new MikroLink();
        foreach ([0=>'00', 127=>'7f', 128=>'8080', 16383=>'bfff', 16384=>'c04000', 2097151=>'dfffff', 2097152=>'e0200000', 268435455=>'efffffff', 268435456=>'f010000000', 4294967295=>'f0ffffffff'] as $length => $hex) {
            self::assertSame($hex, bin2hex($api->encodeLength($length)));
        }
    }

    public function testAllDecodingBoundaries(): void
    {
        $method = new \ReflectionMethod(MikroLink::class, 'readWordLength');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        foreach ([0=>'00', 127=>'7f', 128=>'8080', 16383=>'bfff', 16384=>'c04000', 2097151=>'dfffff', 2097152=>'e0200000', 268435455=>'efffffff', 268435456=>'f010000000', 4294967295=>'f0ffffffff'] as $length => $hex) {
            $api = $this->connected(hex2bin($hex));
            self::assertSame($length, $method->invoke($api));
        }
    }

    public function testParseRecordsAndPreserveValues(): void
    {
        $api = new MikroLink();
        self::assertSame([['name'=>'a=b', 'empty'=>'', 'space'=>' a '], ['name'=>'0']], $api->parseResponse(['!re','=name=a=b','=empty=','=space= a ','!re','=name=0','!done']));
    }

    public function testParseReturnValuesAndEmptyReplies(): void
    {
        $api = new MikroLink();
        foreach (['*1', '', 'a=b', '0'] as $value) {
            self::assertSame($value, $api->parseResponse(['!done','=ret='.$value]));
        }
        self::assertSame([], $api->parseResponse(['!empty','!done']));
        self::assertSame([], $api->parseResponse(null));
    }

    public function testParseMixedRecordsAndErrors(): void
    {
        $api = new MikroLink();
        self::assertSame(['!trap'=>['message'=>'denied'], 0=>['name'=>'ether1']], $api->parseResponse(['!trap','=message=denied','!re','=name=ether1','!done']));
        self::assertSame(['!fatal'=>['message'=>'closed']], $api->parseResponse(['!fatal','=message=closed']));
    }

    public function testModernAuthenticationAndTlsDefaults(): void
    {
        FakeTransport::$connections = [FakeTransport::sentence('!done')];
        $messages = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())->method('debug')->willReturnCallback(static function ($message, array $context = []) use (&$messages): void {
            $messages[] = (string) $message;
        });
        $api = new MikroLink(4, logger: $logger);
        self::assertTrue($api->connect('router.example.com','user','secret',8729,true));
        self::assertSame('tls://router.example.com:8729', FakeTransport::$opened[0][0]);
        self::assertSame(4, FakeTransport::$opened[0][1]);
        self::assertSame(['verify_peer'=>true,'verify_peer_name'=>true], FakeTransport::$opened[0][2]['ssl']);
        self::assertSame(FakeTransport::sentence('/login','=name=user','=password=secret'), FakeTransport::$written);
        self::assertStringNotContainsString('secret', implode(' ', $messages));
        self::assertTrue($api->connected);
    }

    public function testLegacyAuthentication(): void
    {
        $challenge = str_repeat('ab', 16);
        FakeTransport::$connections = [FakeTransport::sentence('!done','=ret='.$challenge).FakeTransport::sentence('!done')];
        $api = new MikroLink();
        self::assertTrue($api->connect('127.0.0.1','user','pass',8728));
        self::assertSame(FakeTransport::sentence('/login','=name=user','=password=pass').FakeTransport::sentence('/login','=name=user','=response=00'.md5("\x00pass".hex2bin($challenge))), FakeTransport::$written);
    }

    public function testRetriesAndIpv6(): void
    {
        FakeTransport::$connections = [null, FakeTransport::sentence('!done')];
        $api = new MikroLink(2, 2, 3);
        self::assertTrue($api->connect('2001:db8::1','user','pass',8728));
        self::assertSame([3], FakeTransport::$sleeps);
        self::assertCount(2, FakeTransport::$opened);
        self::assertSame('tcp://[2001:db8::1]:8728', FakeTransport::$opened[0][0]);
    }

    public function testAuthenticationRejectionAndMalformedChallenge(): void
    {
        FakeTransport::$connections = [FakeTransport::sentence('!trap','=message=denied').FakeTransport::sentence('!done'), FakeTransport::sentence('!done','=ret=')];
        $api = new MikroLink(1, 2);
        self::assertFalse($api->connect('router','user','bad',8728));
        self::assertFalse($api->connected);
        self::assertNull($api->socket);
    }

    public function testConnectionFailureAndExplicitTlsOptOut(): void
    {
        $api = new MikroLink(1, 2, 1);
        self::assertFalse($api->connect('router','user','pass',8729,true,false));
        self::assertSame([1], FakeTransport::$sleeps);
        self::assertSame(['verify_peer'=>false,'verify_peer_name'=>false], FakeTransport::$opened[0][2]['ssl']);
        self::assertFalse($api->connected);
    }

    public function testReconnectClosesPreviousStream(): void
    {
        $api = $this->connected();
        $old = $api->socket;
        FakeTransport::$connections = [FakeTransport::sentence('!done')];
        self::assertTrue($api->connect('router','user','pass',8728));
        self::assertFalse(is_resource($old));
        $api->disconnect();
        $api->disconnect();
        self::assertNull($api->socket);
        self::assertFalse($api->connected);
    }

    public function testInvalidConnectionSettings(): void
    {
        foreach ([[0,1,0,8728,'user'],[1,0,0,8728,'user'],[1,1,-1,8728,'user'],[1,1,0,0,'user'],[1,1,0,65536,'user'],[1,1,0,8728,"user\nbad"]] as [$timeout,$attempts,$delay,$port,$user]) {
            try {
                (new MikroLink($timeout,$attempts,$delay))->connect('router',$user,'pass',$port);
                self::fail('Invalid settings accepted');
            } catch (InvalidArgumentException $e) {
                self::assertSame([], FakeTransport::$opened);
            }
        }
    }

    public function testExecWithoutConnection(): void
    {
        $this->expectException(RuntimeException::class);
        (new MikroLink())->exec('/test');
    }

    public function testInvalidCommandAndParametersDoNotWrite(): void
    {
        $api = $this->connected();
        foreach ([['',null],["/test\n/login",null],['/test',[''=>'value']],['/test',[1=>'value']],['/test',['key'=>[]]],['/test',['key'=>"a\nb"]],['/test',["key\nx"=>'a']]] as [$command,$params]) {
            try {
                $api->exec($command,$params);
                self::fail('Invalid command accepted');
            } catch (InvalidArgumentException $e) {
                self::assertSame('',FakeTransport::$written);
            }
        }
    }

    public function testExecCommandFramingAndQuery(): void
    {
        $api = $this->connected(FakeTransport::sentence('!re','=name=ether1').FakeTransport::sentence('!done'));
        self::assertSame([['name'=>'ether1']],$api->exec('/interface/print',['.proplist'=>'name','?type'=>'ether']));
        self::assertSame(FakeTransport::sentence('/interface/print','=.proplist=name','?type=ether'),FakeTransport::$written);
    }

    public function testExecWithoutParametersAndEmptyArray(): void
    {
        $api = $this->connected(FakeTransport::sentence('!done').FakeTransport::sentence('!done'));
        self::assertSame([],$api->exec('/test'));
        self::assertSame([],$api->exec('/test',[]));
        self::assertSame(str_repeat(FakeTransport::sentence('/test'),2),FakeTransport::$written);
    }

    public function testPartialWritesAndTag(): void
    {
        FakeTransport::$writeChunk = 2;
        $api = $this->connected();
        self::assertTrue($api->write('/test',false));
        self::assertTrue($api->write('=name= a ',7));
        self::assertSame(FakeTransport::sentence('/test','=name= a ','.tag=7'),FakeTransport::$written);
    }

    public function testPartialReadsAndRawResponse(): void
    {
        FakeTransport::$readChunk = 1;
        $api = $this->connected(FakeTransport::sentence('!empty').FakeTransport::sentence('!done'));
        self::assertSame(['!empty','!done'],$api->read(false));
        $api = $this->connected(FakeTransport::sentence('!empty').FakeTransport::sentence('!done'));
        self::assertSame([],$api->read());
    }

    public function testMultiByteWordRead(): void
    {
        $word = '=name='.str_repeat('a',130);
        $api = $this->connected("\x03!re"."\x80\x88".$word."\x00".FakeTransport::sentence('!done'));
        self::assertSame([['name'=>str_repeat('a',130)]],$api->read());
    }

    public function testFatalReplyClosesConnection(): void
    {
        $api = $this->connected(FakeTransport::sentence('!fatal','=message=closed'));
        self::assertSame(['!fatal'=>['message'=>'closed']],$api->read());
        self::assertFalse($api->connected);
        self::assertNull($api->socket);
    }

    public function testReadFailuresCloseConnection(): void
    {
        foreach ([['','EOF',false],["\x80",'EOF',false],["\x05abc",'EOF',false],["\xf1",'unsupported',false],['','timed out',true]] as [$input,$message,$timeout]) {
            FakeTransport::$timeout = $timeout;
            $api = $this->connected($input);
            try {
                $api->read();
                self::fail('Read failure not detected');
            } catch (RuntimeException $e) {
                self::assertStringContainsString($message,$e->getMessage());
                self::assertFalse($api->connected);
                self::assertNull($api->socket);
            }
        }
    }

    public function testWriteFailureClosesConnection(): void
    {
        $api = $this->connected();
        FakeTransport::$writeFailure = true;
        try {
            $api->write('/test');
            self::fail('Write failure not detected');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Unable to write',$e->getMessage());
            self::assertFalse($api->connected);
            self::assertNull($api->socket);
        }
    }
}
