<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\DidKeyResolver;
use PHPUnit\Framework\TestCase;

final class DidKeyResolverTest extends TestCase
{
    private const ED25519_VECTOR = 'z6MkhaXgBZDvotDkL5257faiztiGiC2QtKLGpbnnEGta2doK';
    private const P256_VECTOR = 'zDnaembgSGUhZULN2Caob4HLJPaxBh92N7rtH21TErzqf8HQo';

    private DidKeyResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new DidKeyResolver();
    }

    public function testResolvesKnownEd25519Vector(): void
    {
        $result = $this->resolver->resolve('did:key:'.self::ED25519_VECTOR);

        self::assertSame('did:key:'.self::ED25519_VECTOR, $result['did']);
        self::assertSame(DidKeyResolver::ALG_EDDSA, $result['alg']);
        self::assertSame('Ed25519', $result['crv']);
        self::assertSame('OKP', $result['jwk']['kty']);
        self::assertSame(32, strlen($result['publicKey']));
        self::assertSame(self::ED25519_VECTOR, 'z'.$this->base58Encode("\xed\x01".$result['publicKey']));
    }

    public function testResolvesKnownP256Vector(): void
    {
        $result = $this->resolver->resolve('did:key:'.self::P256_VECTOR);

        self::assertSame('did:key:'.self::P256_VECTOR, $result['did']);
        self::assertSame(DidKeyResolver::ALG_ES256, $result['alg']);
        self::assertSame('P-256', $result['crv']);
        self::assertSame('EC', $result['jwk']['kty']);
        self::assertSame(65, strlen($result['publicKey']));
        self::assertSame("\x04", $result['publicKey'][0]);
        self::assertSame(self::P256_VECTOR, 'z'.$this->base58Encode("\x80\x24".chr(0x02 | (ord($result['publicKey'][64]) & 1)).substr($result['publicKey'], 1, 32)));
    }

    public function testResolveIgnoresFragment(): void
    {
        $result = $this->resolver->resolve('did:key:'.self::ED25519_VECTOR.'#'.self::ED25519_VECTOR);

        self::assertSame(DidKeyResolver::ALG_EDDSA, $result['alg']);
    }

    public function testVerifyEdDsaRoundTrip(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($keypair);
        $public = sodium_crypto_sign_publickey($keypair);
        $did = 'did:key:z'.$this->base58Encode("\xed\x01".$public);

        $resolved = $this->resolver->resolve($did);
        $signature = sodium_crypto_sign_detached('hello world', $secret);

        self::assertTrue($this->resolver->verifySignature($resolved, DidKeyResolver::ALG_EDDSA, 'hello world', $signature));
        self::assertFalse($this->resolver->verifySignature($resolved, DidKeyResolver::ALG_EDDSA, 'tampered', $signature));
        self::assertFalse($this->resolver->verifySignature($resolved, DidKeyResolver::ALG_EDDSA, 'hello world', str_repeat("\x00", 64)));
    }

    public function testVerifyEs256RoundTrip(): void
    {
        $pem = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $details = openssl_pkey_get_details($pem);
        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $uncompressed = "\x04".$x.$y;
        $compressed = chr(0x02 | (ord($y[31]) & 1)).$x;
        $did = 'did:key:z'.$this->base58Encode("\x80\x24".$compressed);

        $resolved = $this->resolver->resolve($did);

        $der = '';
        self::assertTrue(openssl_sign('hello world', $der, $pem, OPENSSL_ALGO_SHA256));
        $raw = $this->derToRawEcSignature($der);

        self::assertTrue($this->resolver->verifySignature($resolved, DidKeyResolver::ALG_ES256, 'hello world', $raw));
        self::assertFalse($this->resolver->verifySignature($resolved, DidKeyResolver::ALG_ES256, 'tampered', $raw));
        self::assertFalse($this->resolver->verifySignature($resolved, DidKeyResolver::ALG_ES256, 'hello world', str_repeat("\x00", 64)));
    }

    public function testKeyConfusionGuard(): void
    {
        $resolved = $this->resolver->resolve('did:key:'.self::ED25519_VECTOR);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Key confusion');

        $this->resolver->verifySignature($resolved, DidKeyResolver::ALG_ES256, 'x', 'y');
    }

    public function testRejectsInvalidBase58(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid base58btc');

        $this->resolver->resolve('did:key:z0O');
    }

    public function testRejectsUnsupportedMethod(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported DID method');

        $this->resolver->resolve('did:web:example.com');
    }

    public function testRejectsUnsupportedMulticodec(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported did:key multicodec');

        $this->resolver->resolve('did:key:z'. $this->base58Encode("\xe7\x01".str_repeat("\x01", 33)));
    }

    public function testRejectsInvalidP256KeyLength(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid P-256 key length');

        $this->resolver->resolve('did:key:z'.$this->base58Encode("\x80\x24".str_repeat("\x01", 31)));
    }

    public function testRejectsPointNotOnCurve(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->resolver->resolve('did:key:z'.$this->base58Encode("\x80\x24"."\x02".str_repeat("\x01", 32)));
    }

    private function base58Encode(string $data): string
    {
        $alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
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
            $encoded .= $alphabet[$temp[$i]];
        }

        return str_repeat('1', $zeros).$encoded;
    }

    private function derToRawEcSignature(string $der): string
    {
        self::assertSame(0x30, ord($der[0]));
        $length = $this->derLengthValue($der, 1);
        $offset = $length['offset'];
        $r = $this->derIntegerValue($der, $offset);
        $s = $this->derIntegerValue($der, $r['offset']);

        return str_pad($r['value'], 32, "\0", STR_PAD_LEFT).str_pad($s['value'], 32, "\0", STR_PAD_LEFT);
    }

    /**
     * @return array{length: int, offset: int}
     */
    private function derLengthValue(string $der, int $offset): array
    {
        $first = ord($der[$offset]);
        if ($first < 0x80) {
            return ['length' => $first, 'offset' => $offset + 1];
        }
        $count = $first & 0x7F;
        $length = 0;
        for ($i = 0; $i < $count; ++$i) {
            $length = ($length << 8) | ord($der[$offset + 1 + $i]);
        }

        return ['length' => $length, 'offset' => $offset + 1 + $count];
    }

    /**
     * @return array{value: string, offset: int}
     */
    private function derIntegerValue(string $der, int $offset): array
    {
        self::assertSame(0x02, ord($der[$offset]));
        $parsed = $this->derLengthValue($der, $offset + 1);
        $value = substr($der, $parsed['offset'], $parsed['length']);
        if (str_starts_with($value, "\0")) {
            $value = ltrim($value, "\0");
        }

        return ['value' => $value, 'offset' => $parsed['offset'] + $parsed['length']];
    }
}
