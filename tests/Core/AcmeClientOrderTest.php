<?php

/*
 * This file is part of the Acme PHP project.
 *
 * (c) Titouan Galopin <galopintitouan@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\AcmePhp\Core;

use AcmePhp\Core\AcmeClient;
use AcmePhp\Core\Http\Base64SafeEncoder;
use AcmePhp\Core\Http\SecureHttpClient;
use AcmePhp\Core\Http\ServerErrorHandler;
use AcmePhp\Core\Protocol\CertificateOrder;
use AcmePhp\Ssl\Generator\KeyPairGenerator;
use AcmePhp\Ssl\Parser\KeyParser;
use AcmePhp\Ssl\Signer\DataSigner;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

class AcmeClientOrderTest extends TestCase
{
    public function testRequestOrderIgnoresChallengesWithoutToken()
    {
        $this->assertOnlyChallengesWithToken($this->createClient()->requestOrder(['example.com']));
    }

    public function testReloadOrderIgnoresChallengesWithoutToken()
    {
        $order = new CertificateOrder([], 'https://acme.test/order/1');

        $this->assertOnlyChallengesWithToken($this->createClient()->reloadOrder($order));
    }

    private function assertOnlyChallengesWithToken(CertificateOrder $order): void
    {
        $types = [];
        foreach ($order->getAuthorizationChallenges('example.com') as $challenge) {
            $types[] = $challenge->getType();
        }

        $this->assertSame(['http-01', 'dns-01'], $types);
    }

    private function createClient(): AcmeClient
    {
        $order = ['status' => 'pending', 'authorizations' => ['https://acme.test/authz/1']];
        $responses = [
            '/dir' => [
                'newNonce' => 'https://acme.test/nonce',
                'newAccount' => 'https://acme.test/account',
                'newOrder' => 'https://acme.test/order',
            ],
            '/nonce' => [],
            '/account' => ['status' => 'valid'],
            '/order' => $order,
            '/order/1' => $order,
            '/authz/1' => [
                'status' => 'pending',
                'identifier' => ['type' => 'dns', 'value' => 'example.com'],
                'challenges' => [
                    ['type' => 'http-01', 'url' => 'https://acme.test/chall/1', 'status' => 'pending', 'token' => 'token-1'],
                    ['type' => 'dns-persist-01', 'url' => 'https://acme.test/chall/2', 'status' => 'pending', 'issuer-domain-names' => ['acme.test']],
                    ['type' => 'dns-01', 'url' => 'https://acme.test/chall/3', 'status' => 'pending', 'token' => 'token-3'],
                ],
            ],
        ];

        $handler = static function (RequestInterface $request) use ($responses) {
            $path = $request->getUri()->getPath();

            return Create::promiseFor(new Response(
                200,
                ['Replay-Nonce' => 'nonce', 'Location' => 'https://acme.test'.$path.'/1'],
                json_encode($responses[$path])
            ));
        };

        return new AcmeClient(
            new SecureHttpClient(
                (new KeyPairGenerator())->generateKeyPair(),
                new Client(['handler' => HandlerStack::create($handler)]),
                new Base64SafeEncoder(),
                new KeyParser(),
                new DataSigner(),
                new ServerErrorHandler()
            ),
            'https://acme.test/dir'
        );
    }
}
