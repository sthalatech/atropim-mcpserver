<?php

declare(strict_types=1);

namespace Mcp\Core;

use Atro\Core\Utils\Config;
use Doctrine\DBAL\Connection as Dbal;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Connections: an app a user approved (OAuth) or a personal token. Each is backed by its own AtroPIM
 * session (AuthToken) that expires with it, so AtroPIM enforces the lifetime and revoking either ends both.
 * Only hashes of tokens are stored.
 */
class Connections
{
    public const ACCESS_TTL = 3600;
    public const CODE_TTL = 600;
    public const REQUEST_TTL = 1800;
    private const LAST_USED_GRANULARITY = 300;

    public function __construct(private readonly ContainerInterface $container)
    {
    }

    // ---- addresses ---------------------------------------------------------------------

    public function baseUrl(?ServerRequestInterface $request = null): string
    {
        $url = $this->config()->get('mcpPublicUrl') ?: $this->config()->get('siteUrl');
        if ($url) {
            return rtrim((string)$url, '/');
        }
        $server = $request?->getServerParams() ?? $_SERVER;
        $header = fn (string $name) => trim(explode(',', (string)($request?->getHeaderLine($name) ?? ''))[0]);
        $proto = $header('X-Forwarded-Proto') ?: (!empty($server['HTTPS']) && $server['HTTPS'] !== 'off' ? 'https' : 'http');
        $host = $header('X-Forwarded-Host') ?: ($request?->getHeaderLine('Host') ?: ($server['HTTP_HOST'] ?? 'localhost'));

        return $proto . '://' . $host;
    }

    public function issuer(?ServerRequestInterface $request = null): string
    {
        return $this->baseUrl($request) . '/api/mcp';
    }

    // ---- tokens --------------------------------------------------------------------------

    public static function newToken(string $prefix): string
    {
        return $prefix . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Signs a sign-in request so the consent page can hand it back unchanged. */
    public function sign(array $data): string
    {
        $data['exp'] = time() + self::REQUEST_TTL;
        $payload = self::b64(json_encode($data, JSON_UNESCAPED_SLASHES));

        return $payload . '.' . self::b64(hash_hmac('sha256', $payload, $this->signingKey(), true));
    }

    public function unsign(string $blob): ?array
    {
        [$payload, $sig] = array_pad(explode('.', $blob, 2), 2, '');
        if (!hash_equals(self::b64(hash_hmac('sha256', $payload, $this->signingKey(), true)), $sig)) {
            return null;
        }
        $data = json_decode((string)base64_decode(strtr($payload, '-_', '+/')), true);

        return is_array($data) && ($data['exp'] ?? 0) >= time() ? $data : null;
    }

    private function signingKey(): string
    {
        $secret = (string)($this->config()->get('cryptKey') ?: $this->config()->get('passwordSalt'));

        return hash_hmac('sha256', 'atropim-mcp-sign-in-request', $secret, true);
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    // ---- policy --------------------------------------------------------------------------

    /**
     * Longest connection the user may create, in days; 0 means it may never expire.
     * Admins: unlimited when mcpAdminNoExpiry. Others: the longest of their roles (direct or through teams)
     * that sets mcpMaxDays, with 0 meaning unlimited; otherwise mcpDefaultMaxDays.
     */
    public function maxDays(Entity $user): int
    {
        $default = max(1, (int)($this->config()->get('mcpDefaultMaxDays') ?: 90));
        if ($user->get('isAdmin')) {
            return $this->config()->get('mcpAdminNoExpiry', true) ? 0 : $default;
        }
        $values = $this->dbal()->fetchFirstColumn(
            'SELECT r.mcp_max_days FROM role r WHERE r.deleted = :f AND r.mcp_max_days IS NOT NULL AND (
                r.id IN (SELECT role_id FROM role_user WHERE user_id = :u AND deleted = :f)
                OR r.id IN (SELECT rt.role_id FROM role_team rt JOIN team_user tu ON tu.team_id = rt.team_id
                            WHERE tu.user_id = :u AND tu.deleted = :f AND rt.deleted = :f))',
            ['u' => $user->id, 'f' => false],
            ['f' => \Doctrine\DBAL\ParameterType::BOOLEAN]
        );
        if (!$values) {
            return $default;
        }
        $values = array_map('intval', $values);

        return in_array(0, $values, true) ? 0 : max($values);
    }

    /** Scopes a user may grant: admin only for administrators, and only what the client may request. */
    public function grantableScopes(Entity $user, ?Entity $client): array
    {
        $scopes = Scopes::ALL;
        if (!$user->get('isAdmin')) {
            $scopes = array_diff($scopes, ['admin']);
        }
        $allowed = $client ? (array)($client->get('scopes') ?: []) : [];
        if ($allowed) {
            $scopes = array_intersect($scopes, Scopes::normalize($allowed));
        }

        return Scopes::normalize(array_values($scopes));
    }

    // ---- clients ---------------------------------------------------------------------------

    public function findClient(string $clientId): ?Entity
    {
        if ($clientId === '') {
            return null;
        }

        return $this->em()->getRepository('McpClient')->where(['clientId' => $clientId, 'isActive' => true])->findOne();
    }

    public function redirectAllowed(Entity $client, string $uri): bool
    {
        $uris = preg_split('/\s+/', trim((string)$client->get('redirectUris'))) ?: [];

        return $uri !== '' && in_array($uri, $uris, true);
    }

    /** Client authentication at the token and revocation endpoints. Public clients pass with PKCE alone. */
    public function authenticateClient(ServerRequestInterface $request, array $form): ?Entity
    {
        $id = (string)($form['client_id'] ?? '');
        $secret = isset($form['client_secret']) ? (string)$form['client_secret'] : null;
        $basic = $request->getHeaderLine('Authorization');
        if (stripos($basic, 'basic ') === 0) {
            [$bid, $bsecret] = array_pad(explode(':', (string)base64_decode(substr($basic, 6)), 2), 2, '');
            $bid = urldecode($bid);
            if ($id !== '' && $id !== $bid) {
                return null;
            }
            [$id, $secret] = [$bid, urldecode($bsecret)];
        }
        $client = $this->findClient($id);
        if (!$client) {
            return null;
        }
        if ($client->get('hasSecret')) {
            if ($secret === null || !hash_equals((string)$client->get('secretHash'), self::hash($secret))) {
                return null;
            }
        }

        return $client;
    }

    // ---- connections --------------------------------------------------------------------------

    /**
     * Creates a connection and the AtroPIM session behind it.
     *
     * @param int $days 0 for no expiry
     */
    public function create(Entity $user, ?Entity $client, string $type, string $name, array $scopes, int $days, array $fields = []): Entity
    {
        $em = $this->em();
        $authToken = $em->getEntity('AuthToken');
        $authToken->set([
            'userId'     => $user->id,
            'name'       => mb_substr('MCP: ' . $name, 0, 255),
            'lifetime'   => $days > 0 ? $days * 24 : 0,
            'idleTime'   => 0,
            'isActive'   => true,
            'lastAccess' => date('Y-m-d H:i:s'),
        ]);
        $em->saveEntity($authToken);

        $connection = $em->getEntity('McpConnection');
        $connection->set($fields + [
            'name'        => mb_substr($name, 0, 255),
            'type'        => $type,
            'userId'      => $user->id,
            'mcpClientId' => $client?->id,
            'scopes'      => Scopes::normalize($scopes),
            'expiresAt'   => $days > 0 ? gmdate('Y-m-d H:i:s', time() + $days * 86400) : null,
            'authTokenId' => $authToken->id,
        ]);
        $em->saveEntity($connection);

        return $connection;
    }

    /** Issues a fresh access and refresh token pair, replacing the previous one. */
    public function issueTokens(Entity $connection): array
    {
        $access = self::newToken('mcpa_');
        $refresh = self::newToken('mcpr_');
        $expires = time() + self::ACCESS_TTL;
        if ($connection->get('expiresAt')) {
            $expires = min($expires, strtotime($connection->get('expiresAt') . ' UTC'));
        }
        $this->dbal()->update('mcp_connection', [
            'access_hash'       => self::hash($access),
            'access_expires_at' => gmdate('Y-m-d H:i:s', $expires),
            'refresh_hash'      => self::hash($refresh),
            'code_hash'         => null,
            'code_data'         => null,
        ], ['id' => $connection->id]);

        return [
            'access_token'  => $access,
            'token_type'    => 'Bearer',
            'expires_in'    => max(1, $expires - time()),
            'refresh_token' => $refresh,
            'scope'         => implode(' ', (array)$connection->get('scopes')),
        ];
    }

    public function findBy(string $column, string $token, ?Entity $client = null): ?Entity
    {
        $where = [$column => self::hash($token)];
        if ($client) {
            $where['mcpClientId'] = $client->id;
        }
        $connection = $this->em()->getRepository('McpConnection')->where($where)->findOne();

        return $connection && !$this->expired($connection) ? $connection : null;
    }

    public function expired(Entity $connection): bool
    {
        $at = $connection->get('expiresAt');

        return $at && strtotime($at . ' UTC') <= time();
    }

    public function revoke(Entity $connection): void
    {
        $this->em()->removeEntity($connection);
    }

    /**
     * Resolves a bearer token (OAuth access token or personal token) to the connection, its user and the
     * AtroPIM session to act with. Null when anything is missing, expired, revoked or deactivated.
     *
     * @return array{connection: Entity, user: Entity, authorization: string}|null
     */
    public function authenticate(string $bearer): ?array
    {
        if ($bearer === '' || strlen($bearer) > 200) {
            return null;
        }
        $connection = $this->findBy('accessHash', $bearer);
        if (!$connection) {
            return null;
        }
        $accessExpires = $connection->get('accessExpiresAt');
        if ($accessExpires && strtotime($accessExpires . ' UTC') <= time()) {
            return null;
        }
        $row = $this->authenticateSession($connection);
        if (!$row) {
            return null;
        }
        $lastUsed = $connection->get('lastUsedAt');
        if (!$lastUsed || strtotime($lastUsed . ' UTC') < time() - self::LAST_USED_GRANULARITY) {
            $this->dbal()->update('mcp_connection', ['last_used_at' => gmdate('Y-m-d H:i:s')], ['id' => $connection->id]);
        }
        $user = $this->em()->getEntity('User', $connection->get('userId'));
        if (!$user) {
            return null;
        }

        return [
            'connection'    => $connection,
            'user'          => $user,
            'authorization' => base64_encode($row['user_name'] . ':' . $row['token']),
            'userName'      => $row['user_name'],
            'token'         => $row['token'],
        ];
    }

    /**
     * The AtroPIM session behind a connection, if it and its user are still active. Revoking the session in
     * AtroPIM (Administration → Auth Tokens) or deactivating the user cuts the connection off.
     *
     * @return array{token: string, user_name: string}|null
     */
    public function authenticateSession(Entity $connection): ?array
    {
        // "user" is reserved in PostgreSQL; quote it for whichever database AtroPIM runs on.
        $userTable = $this->dbal()->quoteIdentifier('user');
        $row = $this->dbal()->fetchAssociative(
            "SELECT t.token, u.user_name FROM auth_token t JOIN $userTable u ON u.id = t.user_id"
            . '
              WHERE t.id = :id AND t.deleted = :f AND t.is_active = :t AND u.deleted = :f AND u.is_active = :t',
            ['id' => (string)$connection->get('authTokenId'), 'f' => false, 't' => true],
            ['f' => \Doctrine\DBAL\ParameterType::BOOLEAN, 't' => \Doctrine\DBAL\ParameterType::BOOLEAN]
        );

        return $row ?: null;
    }

    /** Drops sign-ins whose code was never exchanged. */
    public function cleanup(): void
    {
        $stale = $this->em()->getRepository('McpConnection')->where([
            'codeHash!='      => null,
            'accessHash'      => null,
            'createdAt<'      => gmdate('Y-m-d H:i:s', time() - self::CODE_TTL),
        ])->limit(0, 50)->find();
        foreach ($stale as $connection) {
            $this->revoke($connection);
        }
    }

    public function em(): EntityManager
    {
        return $this->container->get('entityManager');
    }

    private function dbal(): Dbal
    {
        return $this->container->get('connection');
    }

    private function config(): Config
    {
        return $this->container->get('config');
    }
}
