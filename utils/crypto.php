<?php
/**
 * iPick Bridge - Crypto & Auth Utility
 * AES-256-CBC Encryption/Decryption + HMAC-SHA256 Request Signing
 */

class Crypto {
    private static $method = 'aes-256-cbc';

    /**
     * Encrypt data using a passphrase
     */
    public static function encrypt($data, $passphrase) {
        $salt = random_bytes(16);
        $iv = random_bytes(12);
        $key = hash_pbkdf2('sha256', $passphrase, $salt, 210000, 32, true);
        $tag = '';
        $ciphertext = openssl_encrypt($data, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ciphertext === false || strlen($tag) !== 16) { throw new RuntimeException('Encryption failed'); }
        return 'v2:' . base64_encode($salt . $iv . $tag . $ciphertext);
    }

    /**
     * Decrypt data using a passphrase
     */
    public static function decrypt($data, $passphrase) {
        if (strpos((string) $data, 'v2:') === 0) {
            $raw = base64_decode(substr($data, 3), true);
            if ($raw === false || strlen($raw) < 45) return false;
            $key = hash_pbkdf2('sha256', $passphrase, substr($raw, 0, 16), 210000, 32, true);
            return openssl_decrypt(substr($raw, 44), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 16, 12), substr($raw, 28, 16));
        }
        $raw = base64_decode($data, true);
        if ($raw === false) {
            return false;
        }
        $key = hash('sha256', $passphrase, true);
        $ivLen = openssl_cipher_iv_length(self::$method);
        if (strlen($raw) <= $ivLen) {
            return false;
        }
        $iv = substr($raw, 0, $ivLen);
        $encrypted = substr($raw, $ivLen);
        return openssl_decrypt($encrypted, self::$method, $key, 0, $iv);
    }

    /**
     * Generate a cryptographically secure random hex key
     */
    public static function generateSecret($length = 64) {
        $bytes = max(16, (int) ceil($length / 2));
        $raw = function_exists('random_bytes')
            ? random_bytes($bytes)
            : openssl_random_pseudo_bytes($bytes);
        return substr(bin2hex($raw), 0, $length);
    }

    /**
     * Derive non-secret key identifier (first 16 hex chars of SHA-256)
     */
    public static function getKeyId($apiKey) {
        return substr(hash('sha256', (string) $apiKey), 0, 16);
    }

    /**
     * Verify HMAC-SHA256 request signature: hmac_sha256("{timestamp}.{nonce}.{rawBody}", apiKey)
     */
    public static function verifyHmacSignature($timestamp, $nonce, $rawBody, $signature, $apiKey) {
        if (!$timestamp || !$nonce || !$signature || !$apiKey) {
            return false;
        }
        $payload = $timestamp . '.' . $nonce . '.' . $rawBody;
        $expected = hash_hmac('sha256', $payload, (string) $apiKey);
        return hash_equals($expected, strtolower(trim((string) $signature)));
    }

    /**
     * HKDF-SHA256 (uses native hash_hkdf when available, pure PHP fallback otherwise)
     */
    private static function hkdfSha256($ikm, $length, $info, $salt) {
        if (function_exists('hash_hkdf')) {
            return hash_hkdf('sha256', $ikm, $length, $info, $salt);
        }
        $prk = hash_hmac('sha256', $ikm, $salt !== '' ? $salt : str_repeat("\0", 32), true);
        $okm = '';
        $t = '';
        $counter = 1;
        while (strlen($okm) < $length) {
            $t = hash_hmac('sha256', $t . $info . chr($counter), $prk, true);
            $okm .= $t;
            $counter++;
        }
        return substr($okm, 0, $length);
    }

    /**
     * ECDH P-256 + HKDF-SHA256 key derivation from iBot server public key token (IPK1:...)
     * Returns ['bridgeApiKey' => 64-hex, 'bridgePublicKey' => 'IPB1:...']
     */
    public static function deriveBridgeKeyFromServerToken($serverPublicKeyToken, $telegramId) {
        if (!function_exists('openssl_pkey_derive')) {
            throw new Exception('이 PHP 서버는 openssl_pkey_derive(PHP 7.3+)를 지원하지 않습니다. 수동 64자리 키를 사용하세요.');
        }

        $trimmed = trim((string) $serverPublicKeyToken);
        if (strpos($trimmed, 'IPK1:') === 0 || strpos($trimmed, 'IPB1:') === 0) {
            $b64 = substr($trimmed, 5);
            $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($b64, 64, "\n") . "-----END PUBLIC KEY-----\n";
        } elseif (strpos($trimmed, 'BEGIN PUBLIC KEY') !== false) {
            $pem = $trimmed;
        } else {
            throw new Exception('유효하지 않은 아이봇 연결 공개키 형식입니다. (IPK1:... 형식 필요)');
        }

        $serverPubRes = @openssl_pkey_get_public($pem);
        if (!$serverPubRes) {
            throw new Exception('아이봇 연결 공개키 파싱에 실패했습니다.');
        }

        $bridgePrivRes = @openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        if (!$bridgePrivRes) {
            throw new Exception('브릿지 ECDH 키쌍 생성에 실패했습니다.');
        }

        $sharedSecret = @openssl_pkey_derive($serverPubRes, $bridgePrivRes, 32);
        if ($sharedSecret === false || strlen($sharedSecret) === 0) {
            throw new Exception('ECDH 공유 비밀 계산에 실패했습니다.');
        }

        $derivedRaw = self::hkdfSha256($sharedSecret, 32, 'ipick-bridge-v2', (string) $telegramId);
        $details = openssl_pkey_get_details($bridgePrivRes);
        $bridgePubPem = $details['key'] ?? '';
        $bridgePubB64 = preg_replace('/-----BEGIN PUBLIC KEY-----|-----END PUBLIC KEY-----|\s+/', '', $bridgePubPem);

        return [
            'bridgeApiKey' => bin2hex($derivedRaw),
            'bridgePublicKey' => 'IPB1:' . $bridgePubB64,
        ];
    }
}
?>
