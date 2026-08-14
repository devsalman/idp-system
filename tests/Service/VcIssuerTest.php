<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\DidKeyResolver;
use App\Service\VcIssuer;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PHPUnit\Framework\TestCase;

final class VcIssuerTest extends TestCase
{
    private const ISSUER_URL = 'https://idp.example.test';

    private const BASE58_ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    private VcIssuer $issuer;

    private string $publicPem;

    protected function setUp(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $privatePem));
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        $this->publicPem = $details['key'];

        $this->issuer = new VcIssuer(self::ISSUER_URL, $privatePem, 'key-1');
    }

    public function testBuildOfferCarriesPreAuthorizedCodeWithoutTxCode(): void
    {
        $offer = $this->issuer->buildOffer(VcIssuer::CREDENTIAL_STUDENT, 'code-123');

        self::assertSame(self::ISSUER_URL, $offer['credential_issuer']);
        self::assertSame([VcIssuer::CREDENTIAL_STUDENT], $offer['credential_configuration_ids']);
        self::assertSame('code-123', $offer['grants']['urn:ietf:params:oauth:grant-type:pre-authorized_code']['pre-authorized_code']);
        self::assertArrayNotHasKey('tx_code', $offer['grants']['urn:ietf:params:oauth:grant-type:pre-authorized_code']);
    }

    public function testClaimLinkIsAWalletDeepLinkContainingTheOffer(): void
    {
        $offer = $this->issuer->buildOffer(VcIssuer::CREDENTIAL_STUDENT, 'code-abc');
        $link = $this->issuer->claimLink($offer);

        self::assertStringStartsWith('openid-credential-offer://?credential_offer=', $link);
        $raw = substr($link, strlen('openid-credential-offer://?credential_offer='));
        $decoded = json_decode(urldecode($raw), true);
        self::assertIsArray($decoded);
        self::assertSame('code-abc', $decoded['grants']['urn:ietf:params:oauth:grant-type:pre-authorized_code']['pre-authorized_code']);
    }

    public function testIssueAccessTokenReturnsUniquelyHashableToken(): void
    {
        $a = $this->issuer->issueAccessToken();
        $b = $this->issuer->issueAccessToken();

        self::assertNotSame($a['token'], $b['token']);
        self::assertSame($this->issuer->hash($a['token']), $a['hash']);
        self::assertSame(64, strlen($a['hash']));
        self::assertGreaterThan(time(), $a['expiresAt']->getTimestamp());
    }

    public function testSignVcProducesVerifiableRS256Jwt(): void
    {
        $holderJwk = ['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => 'dummy'];
        $did = 'did:key:z6MkhaXgBZDvotDkL5257faiztiGiC2QtKLGpbnnEGta2doK';

        $jwt = $this->issuer->signVc($holderJwk, $did, VcIssuer::CREDENTIAL_STUDENT, [
            'fullname' => 'Budi',
            'nim' => '2020123456',
        ], 'jti-1');

        $decoded = JWT::decode($jwt, new Key($this->publicPem, 'RS256'));
        $payload = json_decode((string) json_encode($decoded), true);

        self::assertSame(self::ISSUER_URL, $payload['iss']);
        self::assertSame($did, $payload['sub']);
        self::assertSame('jti-1', $payload['jti']);
        self::assertSame(['jwk' => $holderJwk], $payload['cnf']);
        self::assertSame(['VerifiableCredential', VcIssuer::CREDENTIAL_STUDENT], $payload['vc']['type']);
        self::assertSame(self::ISSUER_URL, $payload['vc']['issuer']);
        self::assertSame('Budi', $payload['vc']['credentialSubject']['fullname']);
        self::assertSame($did, $payload['vc']['credentialSubject']['id']);
        self::assertArrayHasKey('iat', $payload);
        self::assertArrayHasKey('exp', $payload);
        self::assertArrayHasKey('validFrom', $payload['vc']);
    }

    public function testResolveProofKeyAcceptsEdDsaProof(): void
    {
        $resolver = new DidKeyResolver();
        $keypair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($keypair);
        $public = sodium_crypto_sign_publickey($keypair);
        $did = 'did:key:z'.$this->base58Encode("\xed\x01".$public);

        $header = ['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => $did];
        $payload = ['iss' => $did, 'aud' => self::ISSUER_URL, 'iat' => time(), 'jti' => 'proof-1'];
        $signingInput = $this->b64(json_encode($header)).'.'.$this->b64(json_encode($payload));
        $signature = sodium_crypto_sign_detached($signingInput, $secret);
        $proofJwt = $signingInput.'.'.$this->b64($signature);

        $keyInfo = $this->issuer->resolveProofKey($proofJwt, $resolver);

        self::assertSame($did, $keyInfo['did']);
        self::assertSame('OKP', $keyInfo['jwk']['kty']);
        self::assertSame('Ed25519', $keyInfo['jwk']['crv']);
        self::assertSame('EdDSA', $keyInfo['alg']);
    }

    public function testResolveProofKeyRejectsWrongAudience(): void
    {
        $resolver = new DidKeyResolver();
        $keypair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($keypair);
        $public = sodium_crypto_sign_publickey($keypair);
        $did = 'did:key:z'.$this->base58Encode("\xed\x01".$public);

        $header = ['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => $did];
        $payload = ['iss' => $did, 'aud' => 'https://evil.example', 'iat' => time()];
        $signingInput = $this->b64(json_encode($header)).'.'.$this->b64(json_encode($payload));
        $signature = sodium_crypto_sign_detached($signingInput, $secret);
        $proofJwt = $signingInput.'.'.$this->b64($signature);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('aud');

        $this->issuer->resolveProofKey($proofJwt, $resolver);
    }

    public function testResolveProofKeyRejectsKeyConfusion(): void
    {
        $resolver = new DidKeyResolver();
        $keypair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($keypair);
        $public = sodium_crypto_sign_publickey($keypair);
        $did = 'did:key:z'.$this->base58Encode("\xed\x01".$public);

        $header = ['alg' => 'ES256', 'typ' => 'JWT', 'kid' => $did];
        $payload = ['iss' => $did, 'aud' => self::ISSUER_URL, 'iat' => time()];
        $signingInput = $this->b64(json_encode($header)).'.'.$this->b64(json_encode($payload));
        $signature = sodium_crypto_sign_detached($signingInput, $secret);
        $proofJwt = $signingInput.'.'.$this->b64($signature);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Key confusion');

        $this->issuer->resolveProofKey($proofJwt, $resolver);
    }

    public function testIssuerJwksExposesRsaSigningKey(): void
    {
        $jwks = $this->issuer->issuerJwks();

        self::assertArrayHasKey('keys', $jwks);
        self::assertSame('RSA', $jwks['keys'][0]['kty']);
        self::assertSame('RS256', $jwks['keys'][0]['alg']);
        self::assertSame('key-1', $jwks['keys'][0]['kid']);
        self::assertNotEmpty($jwks['keys'][0]['n']);
        self::assertNotEmpty($jwks['keys'][0]['e']);
    }

    public function testCredentialConfigurationListsSupportedCredentials(): void
    {
        $config = $this->issuer->credentialConfiguration();

        self::assertArrayHasKey(VcIssuer::CREDENTIAL_STUDENT, $config);
        self::assertArrayHasKey(VcIssuer::CREDENTIAL_EMPLOYEE, $config);
        self::assertSame('jwt_vc_json', $config[VcIssuer::CREDENTIAL_STUDENT]['format']);
        self::assertContains('jwt', $config[VcIssuer::CREDENTIAL_STUDENT]['proof_types_supported']);
    }

    private function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base58Encode(string $data): string
    {
        $bytes = array_values(unpack('C*', $data));
        $length = count($bytes);
        $zeros = 0;
        while ($zeros < $length && 0 === $bytes[$zeros]) {
            ++$zeros;
        }
        $input = array_slice($bytes, $zeros);
        $temp = [0];
        foreach ($input as $byte) {
            $carry = $byte;
            for ($i = 0; $i < count($temp); ++$i) {
                $carry += $temp[$i] << 8;
                $temp[$i] = $carry % 58;
                $carry = intdiv($carry, 58);
            }
            while ($carry > 0) {
                $temp[] = $carry % 58;
                $carry = intdiv($carry, 58);
            }
        }
        $encoded = '';
        for ($i = count($temp) - 1; $i >= 0; --$i) {
            $encoded .= self::BASE58_ALPHABET[$temp[$i]];
        }

        return str_repeat('1', $zeros).$encoded;
    }
}
