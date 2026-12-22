<?php

declare(strict_types=1);

namespace Demo\Idp;

use Firebase\JWT\JWT;

/** Signs demo tokens (EdDSA). The wrong ones are wrong in exactly one way, so each shows one defence of the api. */
final readonly class TokenIssuer
{
    public const int LIFETIME_SECONDS = 300;
    private const string SCOPE = 'import:write import:read chaos:write';

    /**
     * @param \Closure(): int $now seconds since the epoch
     */
    public function __construct(
        private KeySet $keys,
        private string $issuer,
        private string $audience,
        private \Closure $now = time(...),
    ) {}

    #[\NoDiscard]
    public function issue(TokenKind $kind): string
    {
        $now = ($this->now)();
        $claims = [
            'iss' => $this->issuer,
            'aud' => TokenKind::WrongAudience === $kind ? 'some-other-service' : $this->audience,
            'sub' => 'demo-client',
            'iat' => $now,
            'exp' => TokenKind::Expired === $kind ? $now - 3600 : $now + self::LIFETIME_SECONDS,
            'jti' => bin2hex(random_bytes(8)),
            'scope' => TokenKind::MissingScope === $kind ? 'profile' : self::SCOPE,
        ];
        $key = $this->keys->current();
        $secret = TokenKind::BadSignature === $kind ? SigningKey::generate()->secretKey : $key->secretKey; // same key id, someone else's key

        return JWT::encode($claims, base64_encode($secret), 'EdDSA', $key->id);
    }

    /** Starts signing with a new key; the previous one stays published for the tokens it signed. */
    public function rotate(): SigningKey
    {
        return $this->keys->rotate();
    }

    /**
     * @return array{keys: list<array<string, string>>}
     */
    public function jwks(): array
    {
        return ['keys' => array_map(static fn(SigningKey $key): array => [
            'kty' => 'OKP',
            'crv' => 'Ed25519',
            'use' => 'sig',
            'alg' => 'EdDSA',
            'kid' => $key->id,
            'x' => $key->publicKey |> base64_encode(...) |> strtr(?, '+/', '-_') |> rtrim(?, '='), // base64url without padding (RFC 7515)
        ], $this->keys->all())];
    }
}
