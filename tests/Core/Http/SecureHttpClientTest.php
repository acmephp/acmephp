<?php

/*
 * This file is part of the Acme PHP project.
 *
 * (c) Titouan Galopin <galopintitouan@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\AcmePhp\Core\Http;

use AcmePhp\Core\Exception\AcmeCoreException;
use AcmePhp\Core\Exception\Server\BadNonceServerException;
use AcmePhp\Core\Http\Base64SafeEncoder;
use AcmePhp\Core\Http\SecureHttpClient;
use AcmePhp\Core\Http\ServerErrorHandler;
use AcmePhp\Core\Protocol\ExternalAccount;
use AcmePhp\Ssl\Generator\KeyPairGenerator;
use AcmePhp\Ssl\KeyPair;
use AcmePhp\Ssl\Parser\KeyParser;
use AcmePhp\Ssl\PrivateKey;
use AcmePhp\Ssl\Signer\DataSigner;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

class SecureHttpClientTest extends TestCase
{
    /**
     * @param bool $willThrow
     *
     * @return SecureHttpClient
     */
    private function createMockedClient(array $responses, $willThrow = false)
    {
        $keyPairGenerator = new KeyPairGenerator();
        $httpClient = new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);

        $errorHandler = $this->getMockBuilder(ServerErrorHandler::class)->getMock();

        if ($willThrow) {
            $errorHandler->expects($this->once())
                ->method('createAcmeExceptionForResponse')
                ->willReturn(new AcmeCoreException());
        }

        return new SecureHttpClient(
            $keyPairGenerator->generateKeyPair(),
            $httpClient,
            new Base64SafeEncoder(),
            new KeyParser(),
            new DataSigner(),
            $errorHandler
        );
    }

    public function testSignKidPayload()
    {
        $client = $this->createMockedClient([]);
        $payload = $client->signKidPayload('/foo', 'account', ['foo' => 'bar']);

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('protected', $payload);
        $this->assertArrayHasKey('payload', $payload);
        $this->assertArrayHasKey('signature', $payload);
        $this->assertSame('{"foo":"bar"}', \base64_decode($payload['payload']));
    }

    public function testSignKidPayloadWithEmptyPayload()
    {
        $client = $this->createMockedClient([]);
        $payload = $client->signKidPayload('/foo', 'account', []);

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('payload', $payload);
        $this->assertSame('{}', \base64_decode($payload['payload']));
    }

    public function testSignKidPayloadWithNullPayload()
    {
        $client = $this->createMockedClient([]);
        $payload = $client->signKidPayload('/foo', 'account');

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('payload', $payload);
        $this->assertSame('', \base64_decode($payload['payload']));
    }

    public function testSignJwkPayload()
    {
        $client = $this->createMockedClient([]);
        $payload = $client->signJwkPayload('/foo', ['foo' => 'bar']);

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('protected', $payload);
        $this->assertArrayHasKey('payload', $payload);
        $this->assertArrayHasKey('signature', $payload);
        $this->assertSame('{"foo":"bar"}', \base64_decode($payload['payload']));
    }

    public function testSignJwkPayloadWithEmptyPayload()
    {
        $client = $this->createMockedClient([]);
        $payload = $client->signJwkPayload('/foo', []);

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('payload', $payload);
        $this->assertSame('{}', \base64_decode($payload['payload']));
    }

    public function testSignJwkPayloadWithNullPayload()
    {
        $client = $this->createMockedClient([]);
        $payload = $client->signJwkPayload('/foo');

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('payload', $payload);
        $this->assertSame('', \base64_decode($payload['payload']));
    }

    public function testValidStringRequest()
    {
        $client = $this->createMockedClient([new Response(200, [], 'foo')], false);
        $body = $client->request('GET', '/foo', ['foo' => 'bar'], false);
        $this->assertEquals('foo', $body);
    }

    public function testValidJsonRequest()
    {
        $client = $this->createMockedClient([new Response(200, [], json_encode(['test' => 'ok']))], false);
        $data = $client->request('GET', '/foo', ['foo' => 'bar'], true);
        $this->assertEquals(['test' => 'ok'], $data);
    }

    public function testInvalidJsonRequest()
    {
        $this->expectException('AcmePhp\Core\Exception\Protocol\ExpectedJsonException');
        $client = $this->createMockedClient([new Response(200, [], 'invalid json')], false);
        $client->request('GET', '/foo', ['foo' => 'bar'], true);
    }

    public function testCreateExternalAccountPayload(): void
    {
        $client = new SecureHttpClient(
            (new KeyPairGenerator())->generateKeyPair(),
            new Client(),
            new Base64SafeEncoder(),
            new KeyParser(),
            new DataSigner(),
            new ServerErrorHandler(),
        );

        $payload = $client->createExternalAccountPayload(new ExternalAccount('id', str_repeat('hmacKey', '100')), 'bar');

        $this->assertArrayHasKey('protected', $payload);
        $this->assertSame('eyJhbGciOiJIUzI1NiIsImtpZCI6ImlkIiwidXJsIjoiYmFyIn0', $payload['protected']);
        $this->assertArrayHasKey('payload', $payload);
        $this->assertStringStartsWith('ey', $payload['payload']);
        $this->assertArrayHasKey('signature', $payload);
        $this->assertNotEmpty($payload['signature']);
    }

    public function testRequestPayload()
    {
        $container = [];

        $stack = HandlerStack::create(new MockHandler([new Response(200, [], json_encode(['test' => 'ok']))]));
        $stack->push(Middleware::history($container));

        $keyPairGenerator = new KeyPairGenerator();

        $dataSigner = $this->getMockBuilder(DataSigner::class)->getMock();
        $dataSigner->expects($this->once())
            ->method('signData')
            ->willReturn('foobar');

        $client = new SecureHttpClient(
            $keyPairGenerator->generateKeyPair(),
            new Client(['handler' => $stack]),
            new Base64SafeEncoder(),
            new KeyParser(),
            $dataSigner,
            $this->getMockBuilder(ServerErrorHandler::class)->getMock()
        );

        $client->request('POST', '/acme/new-reg', $client->signJwkPayload('/acme/new-reg', ['contact' => 'foo@bar.com']), true);

        // Check request object
        $this->assertCount(1, $container);

        /** @var RequestInterface $request */
        $request = $container[0]['request'];

        $this->assertInstanceOf(RequestInterface::class, $request);
        $this->assertEquals('POST', $request->getMethod());
        $this->assertEquals('/acme/new-reg', ($request->getUri() instanceof Uri) ? $request->getUri()->getPath() : $request->getUri());

        $payload = json_decode($request->getBody()->getContents(), true, JSON_THROW_ON_ERROR);

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('protected', $payload);
        $this->assertArrayHasKey('payload', $payload);
        $this->assertArrayHasKey('signature', $payload);
        $this->assertEquals('Zm9vYmFy', $payload['signature']);
    }

    public function testRequestIsSignedAgainWithFreshNonceAfterBadNonce()
    {
        $container = [];
        $client = $this->createClientWithHistory([
            $this->createBadNonceResponse('nonce-2'),
            $this->createBadNonceResponse('nonce-3'),
            new Response(200, [], json_encode(['test' => 'ok'])),
        ], $container);

        $data = $client->request('POST', '/foo', $client->signKidPayload('/foo', 'account', ['foo' => 'bar']));

        $this->assertSame(['test' => 'ok'], $data);
        $this->assertCount(3, $container);

        $encoder = new Base64SafeEncoder();
        $payloads = array_map(static function (array $transaction) {
            return json_decode((string) $transaction['request']->getBody(), true);
        }, $container);
        $protected = array_map(static function (array $payload) use ($encoder) {
            return json_decode($encoder->decode($payload['protected']), true);
        }, $payloads);

        $this->assertSame('nonce-2', $protected[1]['nonce']);
        $this->assertSame('nonce-3', $protected[2]['nonce']);

        foreach ([1, 2] as $retry) {
            $this->assertSame('account', $protected[$retry]['kid']);
            $this->assertSame('/foo', $protected[$retry]['url']);
            $this->assertSame($payloads[0]['payload'], $payloads[$retry]['payload']);
            $this->assertNotSame($payloads[0]['signature'], $payloads[$retry]['signature']);
        }
    }

    public function testRequestStopsRetryingWhenNonceIsAlwaysRejected()
    {
        $container = [];
        $client = $this->createClientWithHistory(array_fill(0, 10, $this->createBadNonceResponse('nonce')), $container);

        try {
            $client->request('POST', '/foo', $client->signKidPayload('/foo', 'account', ['foo' => 'bar']));
            $this->fail('A BadNonceServerException was expected');
        } catch (BadNonceServerException $e) {
            // The first request and 5 retries
            $this->assertCount(6, $container);
        }
    }

    private function createBadNonceResponse(string $freshNonce): Response
    {
        return new Response(400, ['Replay-Nonce' => $freshNonce], json_encode([
            'type' => 'urn:ietf:params:acme:error:badNonce',
            'detail' => 'JWS has an invalid anti-replay nonce',
        ]));
    }

    private function createClientWithHistory(array $responses, array &$container): SecureHttpClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($container));

        return new SecureHttpClient(
            (new KeyPairGenerator())->generateKeyPair(),
            new Client(['handler' => $stack]),
            new Base64SafeEncoder(),
            new KeyParser(),
            new DataSigner(),
            new ServerErrorHandler()
        );
    }

    public function testJwkKeepsLeadingZeroBytesOfEcCoordinates()
    {
        // The y coordinate of this key starts with a zero byte
        $privateKey = new PrivateKey('-----BEGIN PRIVATE KEY-----
MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQgxeGTaNXYEbpHASCc
9OV+Wx9+1SDBy9hwInasofRHcPShRANCAASpGO/jGd2qLVSprt/4pHYwag5p83X4
Cfc9XLScjoaqMABa3C3Tvdvd7QaYo/H0zi3sNj/5epjEnDkDMvuF6RWH
-----END PRIVATE KEY-----
');

        $client = new SecureHttpClient(
            new KeyPair($privateKey->getPublicKey(), $privateKey),
            new Client(),
            new Base64SafeEncoder(),
            new KeyParser(),
            new DataSigner(),
            new ServerErrorHandler()
        );

        $jwk = $client->getJWK();
        $encoder = new Base64SafeEncoder();

        $this->assertSame('P-256', $jwk['crv']);
        $this->assertSame(32, \strlen($encoder->decode($jwk['x'])));
        $this->assertSame(32, \strlen($encoder->decode($jwk['y'])));
        $this->assertSame("\0", $encoder->decode($jwk['y'])[0]);
    }
}
