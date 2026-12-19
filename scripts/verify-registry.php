<?php

declare(strict_types=1);

$registryPath = $argv[1] ?? __DIR__.'/../registry.json';
$publicPath = $argv[2] ?? __DIR__.'/../registry-public-key.txt';
$packagesPath = $argv[3] ?? dirname($registryPath).'/packages.json';

$payload = json_decode((string) file_get_contents($registryPath), true, 512, JSON_THROW_ON_ERROR);
$rawPublicKey = (string) file_get_contents($publicPath);
if (str_starts_with($rawPublicKey, "\xEF\xBB\xBF")) {
    $rawPublicKey = substr($rawPublicKey, 3);
}
$publicKey = base64UrlDecode(trim($rawPublicKey));
$signature = $payload['signature']['value'] ?? null;

if (($payload['schema'] ?? null) !== 1 || ! is_array($payload['modules'] ?? null)) {
    throw new RuntimeException('The registry schema is invalid.');
}

if (($payload['signature']['algorithm'] ?? null) !== 'ed25519' || ! is_string($signature)
    || $publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
    throw new RuntimeException('The registry signature or public key is invalid.');
}

unset($payload['signature']);
$canonicalPayload = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
$signatureBytes = base64UrlDecode($signature);

$verified = $signatureBytes !== false
    && strlen($signatureBytes) === SODIUM_CRYPTO_SIGN_BYTES
    && sodium_crypto_sign_verify_detached($signatureBytes, $canonicalPayload, $publicKey);

if (! $verified && $signatureBytes !== false && strlen($signatureBytes) === SODIUM_CRYPTO_SIGN_BYTES) {
    $sortedCanonicalPayload = json_encode(
        sortAssociativeKeysRecursively($payload),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
    );
    $verified = sodium_crypto_sign_verify_detached($signatureBytes, $sortedCanonicalPayload, $publicKey);
}

if (! $verified) {
    throw new RuntimeException('The registry signature could not be verified.');
}

// Older published catalogs predate this binding and remain verifiable.
// Every newly signed catalog also authenticates the Composer index bytes.
if (isset($payload['packages_sha256'])) {
    $expected = $payload['packages_sha256'];
    if (! is_string($expected) || ! preg_match('/^[a-f0-9]{64}$/D', $expected)
        || ! is_file($packagesPath) || ! hash_equals($expected, (string) hash_file('sha256', $packagesPath))) {
        throw new RuntimeException('The Composer index does not match the signed catalog.');
    }
}

fwrite(STDOUT, 'Registry signature verified.'.PHP_EOL);

/**
 * @param  array<array-key, mixed>  $data
 * @return array<array-key, mixed>
 */
function sortAssociativeKeysRecursively(array $data): array
{
    if (array_is_list($data)) {
        return array_map(
            static fn (mixed $item): mixed => is_array($item) ? sortAssociativeKeysRecursively($item) : $item,
            $data,
        );
    }

    ksort($data);

    foreach ($data as $key => $value) {
        if (is_array($value)) {
            $data[$key] = sortAssociativeKeysRecursively($value);
        }
    }

    return $data;
}

function base64UrlDecode(string $value): string|false
{
    $normalized = strtr($value, '-_', '+/');
    $remainder = strlen($normalized) % 4;

    if ($remainder !== 0) {
        $normalized .= str_repeat('=', 4 - $remainder);
    }

    return base64_decode($normalized, true);
}
