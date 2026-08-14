<?php

declare(strict_types=1);

namespace App\Service;

use phpseclib3\Crypt\EC\BaseCurves\Prime;
use phpseclib3\Crypt\EC\Curves\secp256r1;
use phpseclib3\Math\BigInteger;

class DidKeyResolver
{
    public const ALG_EDDSA = 'EdDSA';
    public const ALG_ES256 = 'ES256';

    private const MULTICODEC_ED25519 = 0xED;
    private const MULTICODEC_P256 = 0x1200;

    private const BASE58_ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    /**
     * @return array{did: string, alg: string, crv: string, jwk: array<string, string>, publicKey: string}
     */
    public function resolve(string $did): array
    {
        $fragment = '';
        if (false !== $pos = strpos($did, '#')) {
            $fragment = substr($did, $pos + 1);
            $did = substr($did, 0, $pos);
        }

        if (!str_starts_with($did, 'did:key:')) {
            throw new \InvalidArgumentException(sprintf('Unsupported DID method for "%s".', $did));
        }

        $bytes = $this->decodeMultibase(substr($did, 8));
        [$code, $keyBytes] = $this->extractMulticodec($bytes);

        return match ($code) {
            self::MULTICODEC_ED25519 => $this->resolveEd25519($did, $fragment, $keyBytes),
            self::MULTICODEC_P256 => $this->resolveP256($did, $fragment, $keyBytes),
            default => throw new \InvalidArgumentException(sprintf('Unsupported did:key multicodec 0x%X.', $code)),
        };
    }

    public function assertAlgMatches(array $resolved, string $alg): void
    {
        if ($resolved['alg'] !== $alg) {
            throw new \InvalidArgumentException(sprintf(
                'Key confusion detected: did:key %s declares algorithm "%s" but proof uses "%s".',
                $resolved['did'],
                $resolved['alg'],
                $alg,
            ));
        }
    }

    public function verifySignature(array $resolved, string $alg, string $signingInput, string $signature): bool
    {
        $this->assertAlgMatches($resolved, $alg);

        return match ($alg) {
            self::ALG_EDDSA => sodium_crypto_sign_verify_detached($signature, $signingInput, $resolved['publicKey']),
            self::ALG_ES256 => $this->verifyEs256($resolved['publicKey'], $signingInput, $signature),
            default => throw new \InvalidArgumentException(sprintf('Unsupported proof algorithm "%s".', $alg)),
        };
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveEd25519(string $did, string $fragment, string $keyBytes): array
    {
        if (32 !== strlen($keyBytes)) {
            throw new \InvalidArgumentException(sprintf('Invalid Ed25519 key length in "%s".', $did));
        }

        return [
            'did' => $did,
            'alg' => self::ALG_EDDSA,
            'crv' => 'Ed25519',
            'jwk' => [
                'kty' => 'OKP',
                'crv' => 'Ed25519',
                'x' => $this->base64UrlEncode($keyBytes),
            ],
            'publicKey' => $keyBytes,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveP256(string $did, string $fragment, string $keyBytes): array
    {
        if (33 !== strlen($keyBytes)) {
            throw new \InvalidArgumentException(sprintf('Invalid P-256 key length in "%s".', $did));
        }

        $curve = new secp256r1();
        if (!$curve instanceof Prime) {
            throw new \RuntimeException('Unexpected curve implementation.');
        }

        try {
            [$xp, $yp] = $curve->derivePoint($keyBytes);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException(sprintf('Invalid P-256 point in "%s": %s', $did, $e->getMessage()));
        }

        $x = $this->paddedBytes($xp->toBytes(), 32);
        $y = $this->paddedBytes($yp->toBytes(), 32);

        return [
            'did' => $did,
            'alg' => self::ALG_ES256,
            'crv' => 'P-256',
            'jwk' => [
                'kty' => 'EC',
                'crv' => 'P-256',
                'x' => $this->base64UrlEncode($x),
                'y' => $this->base64UrlEncode($y),
            ],
            'publicKey' => "\x04".$x.$y,
        ];
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function extractMulticodec(string $bytes): array
    {
        $value = 0;
        $shift = 0;
        $index = 0;
        $length = strlen($bytes);

        while ($index < $length) {
            $byte = ord($bytes[$index++]);
            $value |= ($byte & 0x7F) << $shift;
            if (0 === ($byte & 0x80)) {
                return [$value, substr($bytes, $index)];
            }
            $shift += 7;
        }

        throw new \InvalidArgumentException('Unterminated multicodec varint.');
    }

    private function decodeMultibase(string $value): string
    {
        if ('' === $value) {
            throw new \InvalidArgumentException('Empty multibase value.');
        }

        return match ($value[0]) {
            'z' => $this->base58btcDecode(substr($value, 1)),
            'u' => $this->base64UrlDecode(substr($value, 1)),
            default => throw new \InvalidArgumentException(sprintf('Unsupported multibase prefix "%s".', $value[0])),
        };
    }

    private function base58btcDecode(string $value): string
    {
        if ('' === $value) {
            throw new \InvalidArgumentException('Empty base58btc value.');
        }

        $length = strlen($value);
        $digits = array_fill(0, $length, 0);
        $len = 0;
        for ($i = 0; $i < $length; ++$i) {
            $digit = strpos(self::BASE58_ALPHABET, $value[$i]);
            if (false === $digit) {
                throw new \InvalidArgumentException(sprintf('Invalid base58btc character "%s".', $value[$i]));
            }
            $carry = $digit;
            for ($j = 0; $j < $len; ++$j) {
                $carry += $digits[$j] * 58;
                $digits[$j] = $carry & 0xFF;
                $carry >>= 8;
            }
            while ($carry > 0) {
                $digits[$len++] = $carry & 0xFF;
                $carry >>= 8;
            }
        }

        $result = '';
        for ($i = $len - 1; $i >= 0; --$i) {
            $result .= chr($digits[$i]);
        }

        $leadingOnes = 0;
        while ($leadingOnes < $length && '1' === $value[$leadingOnes]) {
            ++$leadingOnes;
        }

        return str_repeat("\0", $leadingOnes).$result;
    }

    private function base64UrlDecode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'));
        if (false === $decoded || $this->base64UrlEncode($decoded) !== $value) {
            throw new \InvalidArgumentException('Invalid base64url value.');
        }

        return $decoded;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function paddedBytes(string $bytes, int $length): string
    {
        $bytes = ltrim($bytes, "\0");
        if (strlen($bytes) > $length) {
            throw new \InvalidArgumentException('Integer exceeds expected byte length.');
        }

        return str_pad($bytes, $length, "\0", STR_PAD_LEFT);
    }

    private function verifyEs256(string $uncompressedPoint, string $signingInput, string $signature): bool
    {
        if (64 !== strlen($signature)) {
            return false;
        }

        $pem = $this->ecPublicKeyToPem($uncompressedPoint);
        $der = $this->rawEcSignatureToDer(substr($signature, 0, 32), substr($signature, 32));

        return 1 === openssl_verify($signingInput, $der, $pem, OPENSSL_ALGO_SHA256);
    }

    private function ecPublicKeyToPem(string $uncompressedPoint): string
    {
        $ecPublicKeyOid = $this->derOid([1, 2, 840, 10045, 2, 1]);
        $prime256v1Oid = $this->derOid([1, 2, 840, 10045, 3, 1, 7]);
        $algorithm = $this->derSequence($ecPublicKeyOid.$prime256v1Oid);
        $bitString = "\x03".$this->derLength(1 + strlen($uncompressedPoint))."\x00".$uncompressedPoint;
        $spki = $this->derSequence($algorithm.$bitString);

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n").'-----END PUBLIC KEY-----';
    }

    private function rawEcSignatureToDer(string $r, string $s): string
    {
        return $this->derSequence(
            $this->derInteger($this->paddedBytes($r, 32)).$this->derInteger($this->paddedBytes($s, 32)),
        );
    }

    private function derInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ('' === $bytes) {
            $bytes = "\0";
        }
        if (ord($bytes[0]) & 0x80) {
            $bytes = "\0".$bytes;
        }

        return "\x02".$this->derLength(strlen($bytes)).$bytes;
    }

    /**
     * @param array<int, int> $oid
     */
    private function derOid(array $oid): string
    {
        $body = chr(40 * $oid[0] + $oid[1]);
        for ($i = 2, $count = count($oid); $i < $count; ++$i) {
            $value = $oid[$i];
            $chunks = [chr($value & 0x7F)];
            for ($value >>= 7; $value > 0; $value >>= 7) {
                array_unshift($chunks, chr(0x80 | ($value & 0x7F)));
            }
            $body .= implode('', $chunks);
        }

        return "\x06".$this->derLength(strlen($body)).$body;
    }

    private function derSequence(string $content): string
    {
        return "\x30".$this->derLength(strlen($content)).$content;
    }

    private function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }

        $bytes = '';
        while ($length > 0) {
            $bytes = chr($length & 0xFF).$bytes;
            $length >>= 8;
        }

        return chr(0x80 | strlen($bytes)).$bytes;
    }
}
