<?php

declare(strict_types=1);

namespace Inferno\Support;

/**
 * Whose certificates cURL accepts. PHP on Windows comes without a list of
 * certificate authorities, so every HTTPS connection fails there unless
 * php.ini names one; cURL can use the list Windows keeps instead. On other
 * systems it finds the system's by itself.
 */
final class CurlTrust
{
    /**
     * @param string $caFile the only authorities to trust, if not the usual ones
     * @return array<int, int|string> for curl_setopt_array()
     */
    public static function options(string $caFile = ''): array
    {
        if ($caFile !== '') {
            return [CURLOPT_CAINFO => $caFile];
        }
        $named = (string) ini_get('openssl.cafile') . (string) ini_get('curl.cainfo');
        return PHP_OS_FAMILY === 'Windows' && $named === '' ? [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA] : [];
    }
}
