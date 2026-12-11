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
        $key = hash('sha256', $passphrase, true);
        $ivLen = openssl_cipher_iv_length(self::$method);
        $iv = function_exists('random_bytes')
            ? random_bytes($ivLen)
            : openssl_random_pseudo_bytes($ivLen);
        $encrypted = openssl_encrypt($data, self::$method, $key, 0, $iv);
        return base64_encode($iv . $encrypted);
    }

    /**
     * Decrypt data using a passphrase
     */
    public static function decrypt($data, $passphrase) {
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
}
?>
