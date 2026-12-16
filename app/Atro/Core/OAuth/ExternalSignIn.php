<?php
/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

declare(strict_types=1);

namespace Atro\Core\OAuth;

use Atro\Core\OAuth\Entities\ClientEntity;
use Atro\Core\Utils\Config;
use GuzzleHttp\Psr7\Response;
use League\OAuth2\Server\CryptTrait;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class ExternalSignIn
{
    use CryptTrait;

    private const TTL = 600;

    public function __construct(
        private readonly Authorization $authorization,
        private readonly BrowserSession $browserSession,
        private readonly Config $config,
        Keys $keys
    ) {
        $this->setEncryptionKey($keys->getEncryptionKey());
    }

    /** @return array{state: string, cookie: string} */
    public function start(array $data = [], string $returnHash = ''): array
    {
        $state = bin2hex(random_bytes(16));

        return [
            'state'  => $state,
            'cookie' => $this->encrypt(json_encode([
                'state'      => $state,
                'data'       => $data,
                'returnHash' => str_starts_with($returnHash, '#') ? $returnHash : '',
                'expireTime' => time() + self::TTL,
            ])),
        ];
    }

    public function read(string $cookie, string $state): ?array
    {
        $value = $this->decryptCookie($cookie);

        if ($value === null || ($value['expireTime'] ?? 0) < time() || !hash_equals((string)($value['state'] ?? ''), $state)) {
            return null;
        }

        return is_array($value['data'] ?? null) ? $value['data'] : [];
    }

    /**
     * @return array{response: ResponseInterface, sessionId: string|null}
     * @throws OAuthServerException
     */
    public function complete(ServerRequestInterface $request, string $userId): array
    {
        $cookies = $request->getCookieParams();
        $siteUrl = $this->config->getSiteUrl();

        $authorizationRequest = $this->authorization->decryptRequest((string)($cookies[SessionCookie::AUTHORIZATION_REQUEST] ?? ''));
        if ($authorizationRequest !== null) {
            $validatedRequest = $this->authorization->validateQuery($authorizationRequest['query']);

            $client = $validatedRequest->getClient();
            if (!$client instanceof ClientEntity || $client->isConsentRequired()) {
                return [
                    'response'  => (new Response(302))
                        ->withHeader('Location', rtrim($siteUrl, '/') . '/')
                        ->withHeader('Set-Cookie', SessionCookie::buildAuthorizationRequestHeaders(
                            $request,
                            $siteUrl,
                            $this->authorization->encryptRequest($authorizationRequest['query'], $userId)
                        )),
                    'sessionId' => null,
                ];
            }

            $redirectUri = $this->authorization->approve($validatedRequest, $userId);

            return [
                'response'  => (new Response(302))
                    ->withHeader('Location', $redirectUri)
                    ->withHeader('Set-Cookie', SessionCookie::buildAuthorizationRequestClearHeaders($request, $siteUrl)),
                'sessionId' => null,
            ];
        }

        $signIn = $this->decryptCookie((string)($cookies[SessionCookie::EXTERNAL_SIGN_IN] ?? ''));
        $session = $this->browserSession->login($userId, (string)($request->getServerParams()['REMOTE_ADDR'] ?? ''));

        return [
            'response'  => (new Response(302))
                ->withHeader('Location', rtrim($siteUrl, '/') . '/' . (string)($signIn['returnHash'] ?? ''))
                ->withHeader('Set-Cookie', SessionCookie::buildSessionHeaders($request, $siteUrl, $session['sessionId'])),
            'sessionId' => $session['id'],
        ];
    }

    public function fail(ServerRequestInterface $request, string $message): ResponseInterface
    {
        $siteUrl = $this->config->getSiteUrl();

        return (new Response(302))
            ->withHeader('Location', rtrim($siteUrl, '/') . '/')
            ->withHeader('Set-Cookie', SessionCookie::buildSignInErrorHeader($request, $siteUrl, $message));
    }

    private function decryptCookie(string $cookie): ?array
    {
        try {
            $value = json_decode($this->decrypt($cookie), true);
        } catch (\Throwable $e) {
            return null;
        }

        return is_array($value) ? $value : null;
    }
}
