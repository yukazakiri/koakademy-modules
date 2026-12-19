<?php

declare(strict_types=1);

$sourcePath = $argv[1] ?? __DIR__.'/../registry.json';
$privatePath = $argv[2] ?? getenv('REGISTRY_PRIVATE_KEY') ?: __DIR__.'/../keys/private.key';
$outputPath = $argv[3] ?? __DIR__.'/../registry.json';
$packagesPath = $argv[4] ?? dirname($sourcePath).'/packages.json';

$payload = json_decode((string) file_get_contents($sourcePath), true, 512, JSON_THROW_ON_ERROR);

if (! is_array($payload) || ($payload['schema'] ?? null) !== 1 || ! is_array($payload['modules'] ?? null)
    || ! array_is_list($payload['modules'])) {
    throw new RuntimeException('The registry payload must be a JSON object.');
}

unset($payload['signature']);
if (! is_file($packagesPath)) {
    throw new RuntimeException('The matching packages.json is required when signing.');
}
$payload['packages_sha256'] = hash_file('sha256', $packagesPath);
$payload = sortAssociativeKeysRecursively($payload);

$rawPrivateKey = (string) file_get_contents($privatePath);
if (str_starts_with($rawPrivateKey, "\xEF\xBB\xBF")) {
    $rawPrivateKey = substr($rawPrivateKey, 3);
}
$privateKey = base64UrlDecode(trim($rawPrivateKey));

if ($privateKey === false || strlen($privateKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
    throw new RuntimeException('The registry private key is invalid.');
}

$canonicalPayload = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
$payload['signature'] = [
    'algorithm' => 'ed25519',
    'value' => base64UrlEncode(sodium_crypto_sign_detached($canonicalPayload, $privateKey)),
];
sodium_memzero($privateKey);

if (file_put_contents($outputPath, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL, LOCK_EX) === false) {
    throw new RuntimeException("Unable to write signed registry [{$outputPath}].");
}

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

function base64UrlEncode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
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
