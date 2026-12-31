<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\ActivityPub;

use CurlHandle;
use FediE2EE\PKD\Crypto\{
    Exceptions\CryptoException,
    Exceptions\NetworkException,
    PublicKey
};
use FediE2EE\PKDServer\Exceptions\{
    CacheException,
    DependencyException,
    FetchException
};
use FediE2EE\PKDServer\{
    AppCache,
    ServerConfig
};
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use ParagonIE\Certainty\{
    Exception\CertaintyException,
    Fetch
};
use Psr\SimpleCache\InvalidArgumentException;
use SodiumException;
use function array_key_exists,
    explode,
    filter_var,
    is_array,
    is_null,
    is_object,
    json_decode,
    json_last_error_msg,
    ltrim,
    parse_url,
    property_exists,
    str_replace,
    str_starts_with,
    substr,
    trim;

class WebFinger
{
    protected AppCache $canonicalCache;
    protected AppCache $inboxCache;
    protected AppCache $pkCache;

    protected Client $http;
    protected Fetch $fetch;

    /**
     * @throws CertaintyException
     * @throws DependencyException
     * @throws SodiumException
     */
    public function __construct(?ServerConfig $config = null, ?Client $client = null, ?Fetch $fetch = null)
    {
        if (is_null($config)) {
            $config = $GLOBALS['pkdConfig'];
            if (!($config instanceof ServerConfig)) {
                throw new DependencyException('config not injected');
            }
        }
        $this->canonicalCache = new AppCache($config, 'webfinger-canonical', 3600);
        $this->inboxCache = new AppCache($config, 'webfinger-inbox', 60);
        $this->pkCache = new AppCache($config, 'webfinger-public-key', 60);
        if (is_null($fetch)) {
            $fetch = $config->getCaCertFetch();
        }
        $this->fetch = $fetch;
        if (is_null($client)) {
            $client = new Client([
                'verify' => $this->fetch->getLatestBundle(
                    true,
                    !defined('IS_TESTING')
                )->getFilePath()
            ]);
        }
        $this->http = $client;
    }

    /**
     * @api
     */
    public function clearCaches(): void
    {
        if (!$this->canonicalCache->clear()) {
            throw new CacheException();
        }
        $this->inboxCache->clear();
        $this->pkCache->clear();
    }

    /**
     * @throws CacheException
     * @throws GuzzleException
     * @throws InvalidArgumentException
     * @throws NetworkException
     * @throws SodiumException
     */
    public function canonicalize(string $actorUsernameOrUrl): string
    {
        $result = $this->canonicalCache->cache(
            $actorUsernameOrUrl,
            fn () => $this->lookup($actorUsernameOrUrl)
        );
        if (!$result) {
            throw new CacheException('Could not lookup actor ' . $actorUsernameOrUrl);
        }
        return $result;
    }

    /**
     * @throws NetworkException
     * @throws GuzzleException
     */
    protected function lookup(string $identifier): string
    {
        if (str_starts_with($identifier, 'http://') || str_starts_with($identifier, 'https://')) {
            if (!filter_var($identifier, FILTER_VALIDATE_URL)) {
                throw new NetworkException('Invalid actor URL');
            }
            if (!parse_url($identifier, PHP_URL_HOST)) {
                throw new NetworkException('Invalid actor URL');
            }
            if (str_starts_with($identifier, 'http://')) {
                return 'https://' . substr($identifier, 7);
            }
            return $identifier;
        }
        if (str_starts_with($identifier, '@')) {
            $identifier = substr($identifier, 1);
        }
        return $this->lookupUsername($identifier);
    }

    /**
     * @throws NetworkException
     * @psalm-taint-escape ssrf
     *
     * @throws NetworkException
     */
    private static function httpsUrl(string $url): string
    {
        if (!str_starts_with($url, 'https://')) {
            throw new NetworkException('Expected an HTTPS URL');
        }
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            throw new NetworkException('Invalid HTTPS URL');
        }
        $parts = parse_url($url);
        if (!isset($parts['host'])) {
            throw new NetworkException('Missing HTTPS host');
        }
        if (isset($parts['user'])) {
            throw new NetworkException('Unexpected credentials in HTTPS URL');
        }
        return $url;
    }

    /**
     * @return array<string, mixed>
     */
    public static function requestOptions(): array
    {
        return [
            'allow_redirects' => false,
            'proxy' => '',
            'curl' => [
                CURLOPT_PREREQFUNCTION => static function (CurlHandle $handle, string $address): int {
                    if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                        return CURL_PREREQFUNC_ABORT;
                    }
                    return CURL_PREREQFUNC_OK;
                },
            ],
        ];
    }

    /**
     * Fetch an entire remote WebFinger response.
     *
     * @return array<string, mixed>
     * @throws GuzzleException
     * @throws NetworkException
     */
    public function fetch(string $identifier): array
    {
        $account = ltrim($identifier, '@');
        $parts = explode('@', $account, 2);
        if (empty($parts[0])) {
            throw new NetworkException('Missing WebFinger username');
        }
        $host = $parts[1] ?? '';
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new NetworkException('Invalid WebFinger host');
        }
        $username = rawurlencode($parts[0]);
        $url = "https://{$host}/.well-known/webfinger?resource=acct:{$username}@{$host}";
        $response = $this->http->get(self::httpsUrl($url), self::requestOptions());
        if ($response->getStatusCode() !== 200) {
            throw new NetworkException('Could not connect to ' . $host);
        }
        $jrd = json_decode($response->getBody()->getContents(), true);
        if (!is_array($jrd)) {
            throw new NetworkException('Invalid JSON: ' . json_last_error_msg());
        }
        return $jrd;
    }

    /**
     * @throws GuzzleException
     * @throws NetworkException
     */
    protected function lookupUsername(string $identifier): string
    {
        $jrd = $this->fetch($identifier);
        if (!array_key_exists('links', $jrd)) {
            throw new NetworkException('Could not lookup ' . $identifier);
        }
        foreach ($jrd['links'] as $link) {
            if ($link['rel'] === 'self' && ($link['type'] ?? '') === 'application/activity+json') {
                return $link['href'];
            }
        }
        throw new NetworkException('Could not lookup ' . $identifier);
    }

    /**
     * @throws GuzzleException
     * @throws NetworkException
     */
    protected function lookupUrl(string $url): string
    {
        $response = $this->http->get(self::httpsUrl($url), self::requestOptions());
        if ($response->getStatusCode() !== 200) {
            throw new NetworkException('Could not connect to ' . $url);
        }
        $actor = json_decode($response->getBody()->getContents(), true);
        if (!is_array($actor)) {
            throw new NetworkException('Invalid JSON');
        }
        if (empty($actor['id'])) {
            throw new NetworkException('No id found');
        }
        return $actor['id'];
    }

    /**
     * @throws CacheException
     * @throws GuzzleException
     * @throws InvalidArgumentException
     * @throws NetworkException
     * @throws SodiumException
     */
    public function getInboxUrl(string $actorUrl): string
    {
        $url = $this->inboxCache->cache($actorUrl, function () use ($actorUrl) {
            $canonicalUrl = $this->canonicalize($actorUrl);
            $options = self::requestOptions();
            $options['headers'] = ['Accept' => 'application/activity+json'];
            $raw = $this->http->get(self::httpsUrl($canonicalUrl), $options);
            $decoded = json_decode($raw->getBody()->getContents());
            if (!is_object($decoded)) {
                throw new NetworkException('Could not decode ' . $canonicalUrl);
            }
            if (!is_string($decoded->inbox ?? null)) {
                throw new NetworkException('Could not decode ' . $canonicalUrl);
            }
            return $decoded->inbox;
        });
        if (!$url) {
            throw new CacheException('Could not retrieve ' . $actorUrl);
        }
        return self::httpsUrl($url);
    }

    /**
     * @throws CryptoException
     * @throws FetchException
     * @throws InvalidArgumentException
     * @throws SodiumException
     */
    public function getPublicKey(string $actorUrl): PublicKey
    {
        $publicKey = $this->pkCache->cache($actorUrl, function () use ($actorUrl) {
            if (!str_starts_with($actorUrl, 'https://')) {
                throw new FetchException('Expected a canonical HTTPS Actor ID');
            }
            if (!filter_var($actorUrl, FILTER_VALIDATE_URL)) {
                throw new FetchException('Expected a canonical HTTPS Actor ID');
            }
            return $this->getPublicKeyFromActivityPub($actorUrl)->toString();
        });
        if (!$publicKey) {
            throw new FetchException("Could not fetch public key for {$actorUrl}");
        }
        return PublicKey::fromString($publicKey);
    }

    public function trimUsername(string $username): string
    {
        return trim(str_replace('/', '', $username));
    }

    /**
     * @throws CryptoException
     * @throws FetchException
     */
    protected function getPublicKeyFromActivityPub(string $actorUrl): PublicKey
    {
        try {
            $response = $this->http->get(self::httpsUrl($actorUrl), self::requestOptions());
        } catch (GuzzleException|NetworkException $e) {
            throw new FetchException("Could not fetch ActivityPub data for {$actorUrl}", 0, $e);
        }
        if ($response->getStatusCode() !== 200) {
            throw new FetchException("Could not fetch ActivityPub data for {$actorUrl}");
        }
        $actor = json_decode($response->getBody()->getContents());
        if (!is_object($actor)) {
            throw new FetchException("Could not parse ActivityPub data for {$actorUrl}");
        }

        if (($actor->id ?? null) !== $actorUrl) {
            throw new FetchException('Actor document ID mismatch');
        }
        // Prefer FEP-521a over the incumbent publicKey approach:
        if (property_exists($actor, 'assertionMethod')) {
            if (is_array($actor->assertionMethod)) {
                /** @var object{type: string, id: string, controller: string, publicKeyMultibase: string} $assertionMethod */
                foreach ($actor->assertionMethod as $assertionMethod) {
                    if (($assertionMethod->controller ?? null) !== $actorUrl) {
                        continue;
                    }
                    try {
                        return PublicKey::fromMultibase($assertionMethod->publicKeyMultibase);
                    } catch (CryptoException) {
                        // We skip this key if it cannot be used
                    }
                }
            }
        }

        // Fallback to the actor's publicKey object, which we hope isn't RSA:
        if (!isset($actor->publicKey)) {
            throw new FetchException("Could not find public key for {$actorUrl}");
        }
        if (($actor->publicKey->owner ?? null) !== $actorUrl) {
            throw new FetchException("Could not find public key for {$actorUrl}");
        }
        if (!isset($actor->publicKey->publicKeyPem)) {
            throw new FetchException("Could not find public key for {$actorUrl}");
        }

        // This will throw if a non-Ed25519 and non-MLDSA-44 public key is defined:
        return $this->pemToPublicKey($actor->publicKey->publicKeyPem);
    }

    /**
     * Used for unit tests. Sets a canonical value to bypass the live webfinger query.
     *
     * @param string $index
     * @param string $value
     * @return void
     *
     * @throws CacheException
     * @throws SodiumException
     * @throws InvalidArgumentException
     */
    public function setCanonicalForTesting(string $index, string $value): void
    {
        // Use deriveKey() to get the namespace prefix:
        $key = $this->canonicalCache->deriveKey($index);
        if (!$this->canonicalCache->set($key, $value)) {
            throw new CacheException('Could not set ' . $index . ' to ' . $key);
        }
    }

    /**
     * @throws CryptoException
     */
    protected function pemToPublicKey(string $pem): PublicKey
    {
        try {
            return PublicKey::importPem($pem);
        } catch (CryptoException) {
            return PublicKey::importPem($pem, 'ed25519');
        }
    }
}
