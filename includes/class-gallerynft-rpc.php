<?php

if (!defined('ABSPATH')) {
    exit;
}

final class GalleryNFT_RPC
{
    private string $rpc_url;
    private array $evm_rpc_urls;
    private bool $allow_data_media;

    public function __construct(string $rpc_url, array $evm_rpc_urls = [], bool $allow_data_media = true)
    {
        $this->rpc_url = trim($rpc_url);
        $this->evm_rpc_urls = $evm_rpc_urls;
        $this->allow_data_media = $allow_data_media;
    }

    public function get_gallery(string $contract, string $token_id): array
    {
        $gallery = $this->call_and_decode_tuple(
            $contract,
            $this->selector('getGallery(uint256)') . $this->uint256($token_id),
            ['string', 'string', 'uint64', 'uint64', 'address']
        );

        return [
            'title' => (string) ($gallery[0] ?? ''),
            'description' => (string) ($gallery[1] ?? ''),
            'createdAt' => (int) ($gallery[2] ?? 0),
            'updatedAt' => (int) ($gallery[3] ?? 0),
            'owner' => (string) ($gallery[4] ?? ''),
        ];
    }

    public function token_uri(string $contract, string $token_id): ?array
    {
        $raw = $this->call_and_decode_string(
            $contract,
            $this->selector('tokenURI(uint256)') . $this->uint256($token_id)
        );
        if (!$raw) {
            return null;
        }
        return [
            'raw' => $raw,
            'metadata' => $this->decode_token_uri_json($raw),
        ];
    }

    public function get_code(string $contract): string
    {
        if (!$this->rpc_url || !preg_match('/^0x[a-fA-F0-9]{40}$/', $contract)) {
            throw new RuntimeException('Invalid RPC URL or contract address.');
        }
        $body = [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'eth_getCode',
            'params' => [$contract, 'latest'],
        ];
        $response = wp_remote_post($this->rpc_url, [
            'timeout' => 15,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => wp_json_encode($body),
        ]);
        if (is_wp_error($response)) {
            throw new RuntimeException($response->get_error_message());
        }
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!empty($decoded['error'])) {
            throw new RuntimeException((string) ($decoded['error']['message'] ?? 'RPC error'));
        }
        return (string) ($decoded['result'] ?? '0x');
    }

    public function contract_name_symbol(string $contract): array
    {
        return [
            'name' => $this->call_and_decode_string($contract, $this->selector('name()')),
            'symbol' => $this->call_and_decode_string($contract, $this->selector('symbol()')),
        ];
    }

    public function get_gallery_items(string $contract, string $token_id): array
    {
        $raw = $this->eth_call($contract, $this->selector('getGalleryItems(uint256)') . $this->uint256($token_id));
        return $this->decode_bytes32_array($raw);
    }

    public function get_item(string $contract, string $token_id, string $item_key): array
    {
        $args = $this->uint256($token_id) . $this->bytes32($item_key);
        $packed_ref = (string) $this->decode_abi_value(
            $this->eth_call($contract, $this->selector('getItemPackedRef(uint256,bytes32)') . $args),
            'bytes'
        );
        $fields = $this->call_and_decode_tuple(
            $contract,
            $this->selector('getItemFields(uint256,bytes32)') . $args,
            ['uint32', 'string', 'string']
        );

        return [
            'packedRef' => $packed_ref,
            'addedAt' => 0,
            'removedAt' => 0,
            'displayOrder' => (int) ($fields[0] ?? 0),
            'label' => (string) ($fields[1] ?? ''),
            'note' => (string) ($fields[2] ?? ''),
        ];
    }

    public function fetch_item_metadata(array $decoded_ref): array
    {
        if (($decoded_ref['kind'] ?? '') === 'evm') {
            return $this->fetch_evm_metadata(
                (string) $decoded_ref['chainId'],
                $decoded_ref['contract'],
                (string) $decoded_ref['tokenId']
            );
        }
        if (($decoded_ref['kind'] ?? '') === 'tezos') {
            $metadata = $this->fetch_tezos_metadata($decoded_ref['contract'], (string) $decoded_ref['tokenId']);
            $metadata['marketplace'] = [
                'label' => 'objkt',
                'url' => sprintf(
                    'https://objkt.com/tokens/%s/%s',
                    rawurlencode((string) $decoded_ref['contract']),
                    rawurlencode((string) $decoded_ref['tokenId'])
                ),
            ];
            return $metadata;
        }
        return [];
    }

    public function decode_packed_ref(string $packed_ref): array
    {
        $hex = $this->strip_0x($packed_ref);
        $bytes = hex2bin($hex);
        if ($bytes === false || strlen($bytes) < 1) {
            return ['kind' => 'unknown'];
        }

        $kind = ord($bytes[0]);
        if ($kind === 0 && strlen($bytes) === 41) {
            return [
                'kind' => 'evm',
                'chainId' => $this->read_uint_be(substr($bytes, 1, 8)),
                'contract' => '0x' . bin2hex(substr($bytes, 9, 20)),
                'tokenId' => $this->read_uint_be(substr($bytes, 29, 12)),
            ];
        }

        if ($kind === 1 && strlen($bytes) === 30) {
            $hash = substr($bytes, 2, 20);
            return [
                'kind' => 'tezos',
                'tezosNet' => ord($bytes[1]),
                'contract' => $this->kt1_from_hash($hash),
                'tokenId' => $this->read_uint_be(substr($bytes, 22, 8)),
            ];
        }

        return ['kind' => 'unknown'];
    }

    private function fetch_evm_metadata(string $chain_id, string $contract, string $token_id): array
    {
        try {
            $rpc = $this->rpc_for_chain($chain_id);
            $reader = new self($rpc, $this->evm_rpc_urls, $this->allow_data_media);
            $token_uri = $reader->call_and_decode_string(
                $contract,
                $this->selector('tokenURI(uint256)') . $this->uint256($token_id)
            );
            if (!$token_uri) {
                return [];
            }
            return $this->normalize_metadata($this->fetch_metadata_uri($token_uri));
        } catch (Throwable $err) {
            return [];
        }
    }

    private function rpc_for_chain(string $chain_id): string
    {
        $candidate = trim((string) ($this->evm_rpc_urls[$chain_id] ?? ''));
        return $candidate ?: $this->rpc_url;
    }

    private function fetch_tezos_metadata(string $contract, string $token_id): array
    {
        $url = add_query_arg(
            [
                'contract' => $contract,
                'tokenId' => $token_id,
                'limit' => 1,
            ],
            'https://api.tzkt.io/v1/tokens'
        );
        $response = wp_remote_get($url, ['timeout' => 12]);
        if (is_wp_error($response)) {
            return [];
        }
        $rows = json_decode((string) wp_remote_retrieve_body($response), true);
        $token = is_array($rows) ? ($rows[0] ?? null) : null;
        $metadata = is_array($token) ? ($token['metadata'] ?? []) : [];
        if (!is_array($metadata)) {
            $metadata = [];
        }
        foreach (['artifactUri', 'displayUri', 'thumbnailUri'] as $key) {
            if (empty($metadata[$key]) && !empty($token[$key])) {
                $metadata[$key] = $token[$key];
            }
        }
        return $this->normalize_metadata($metadata);
    }

    private function fetch_metadata_uri(string $uri): array
    {
        if ($this->starts_with($uri, 'data:application/json;base64,')) {
            $json = base64_decode(substr($uri, strlen('data:application/json;base64,')));
            $decoded = json_decode((string) $json, true);
            return is_array($decoded) ? $decoded : [];
        }

        $url = $this->resolve_uri($uri);
        if (!$this->starts_with($url, 'https://')) {
            return [];
        }
        $response = wp_remote_get($url, ['timeout' => 12, 'limit_response_size' => 1024 * 1024]);
        if (is_wp_error($response)) {
            return [];
        }
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        return is_array($decoded) ? $decoded : [];
    }

    private function normalize_metadata(array $metadata): array
    {
        $image = $metadata['image_url'] ?? $metadata['image'] ?? $metadata['displayUri'] ?? $metadata['thumbnailUri'] ?? '';
        $animation = $metadata['animation_url'] ?? $metadata['artifactUri'] ?? '';
        $image_mime = '';
        $animation_mime = '';
        if (!empty($metadata['formats']) && is_array($metadata['formats'])) {
            foreach ($metadata['formats'] as $format) {
                $mime = strtolower((string) ($format['mimeType'] ?? ''));
                $uri = (string) ($format['uri'] ?? '');
                if ($image && $uri && $uri === $image) {
                    $image_mime = $mime;
                }
                if (!$animation && ($this->contains($mime, 'video') || $this->contains($mime, 'html') || $this->contains($mime, 'svg'))) {
                    $animation = (string) ($format['uri'] ?? '');
                    $animation_mime = $mime;
                    break;
                }
                if ($animation && $uri && $uri === $animation) {
                    $animation_mime = $mime;
                }
            }
        }
        if (!$animation_mime && !empty($metadata['animation_details']['format'])) {
            $animation_mime = strtolower((string) $metadata['animation_details']['format']);
        }

        $artist = $metadata['artist'] ?? $metadata['created_by'] ?? '';
        if (!$artist && !empty($metadata['creators']) && is_array($metadata['creators'])) {
            $artist = implode(', ', $metadata['creators']);
        }
        if (!$artist && !empty($metadata['authors']) && is_array($metadata['authors'])) {
            $artist = implode(', ', $metadata['authors']);
        }

        return [
            'name' => $this->limit_text((string) ($metadata['name'] ?? ''), 180),
            'description' => $this->limit_text((string) ($metadata['description'] ?? ''), 2000),
            'image' => $image ? $this->safe_media_uri((string) $image) : '',
            'animation' => $animation ? $this->safe_media_uri((string) $animation) : '',
            'mime' => $animation_mime,
            'imageMime' => $image_mime,
            'artist' => $this->limit_text((string) $artist, 180),
            'raw' => $metadata,
        ];
    }

    private function safe_media_uri(string $uri): string
    {
        $uri = trim($this->resolve_uri($uri));
        if ($uri === '') {
            return '';
        }
        if ($this->starts_with($uri, 'data:')) {
            if (!$this->allow_data_media) {
                return '';
            }
            $allowed = [
                'data:image/svg+xml',
                'data:image/png',
                'data:image/jpeg',
                'data:image/gif',
                'data:image/webp',
                'data:text/html',
            ];
            foreach ($allowed as $prefix) {
                if ($this->starts_with(strtolower($uri), $prefix)) {
                    return strlen($uri) <= 2 * 1024 * 1024 ? $uri : '';
                }
            }
            return '';
        }
        if (!$this->starts_with($uri, 'https://')) {
            return '';
        }
        $host = strtolower((string) wp_parse_url($uri, PHP_URL_HOST));
        if (!$host || $host === 'localhost' || $host === '127.0.0.1' || $host === '::1') {
            return '';
        }
        if (preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.)/', $host)) {
            return '';
        }
        return $uri;
    }

    private function limit_text(string $value, int $max): string
    {
        $value = wp_strip_all_tags($value);
        return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
    }

    private function resolve_uri(string $uri): string
    {
        if ($this->starts_with($uri, 'ipfs://')) {
            return 'https://ipfs.io/ipfs/' . substr($uri, 7);
        }
        if ($this->starts_with($uri, 'ar://')) {
            return 'https://arweave.net/' . substr($uri, 5);
        }
        return $uri;
    }

    private function call_and_decode_string(string $contract, string $data): string
    {
        $raw = $this->eth_call($contract, $data);
        return (string) $this->decode_abi_value($raw, 'string');
    }

    private function call_and_decode_tuple(string $contract, string $data, array $types): array
    {
        $raw = $this->eth_call($contract, $data);
        return $this->decode_tuple($raw, $types);
    }

    private function eth_call(string $contract, string $data): string
    {
        if (!$this->rpc_url || !preg_match('/^0x[a-fA-F0-9]{40}$/', $contract)) {
            throw new RuntimeException('Invalid RPC URL or contract address.');
        }

        $body = [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'eth_call',
            'params' => [
                ['to' => $contract, 'data' => '0x' . $this->strip_0x($data)],
                'latest',
            ],
        ];
        $response = wp_remote_post($this->rpc_url, [
            'timeout' => 15,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => wp_json_encode($body),
        ]);
        if (is_wp_error($response)) {
            throw new RuntimeException($response->get_error_message());
        }
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!empty($decoded['error'])) {
            throw new RuntimeException((string) ($decoded['error']['message'] ?? 'RPC error'));
        }
        return (string) ($decoded['result'] ?? '0x');
    }

    private function selector(string $signature): string
    {
        $map = [
            'name()' => '06fdde03',
            'symbol()' => '95d89b41',
            'tokenURI(uint256)' => 'c87b56dd',
            'getGallery(uint256)' => 'e3fbf314',
            'getGalleryItems(uint256)' => '7e052bd7',
            'getItem(uint256,bytes32)' => '951737d7',
            'getItemPackedRef(uint256,bytes32)' => 'b757431f',
            'getItemFields(uint256,bytes32)' => '0b8fad61',
        ];
        return $map[$signature] ?? '';
    }

    private function uint256(string $value): string
    {
        return str_pad($this->decimal_to_hex($value), 64, '0', STR_PAD_LEFT);
    }

    private function bytes32(string $value): string
    {
        return str_pad(substr($this->strip_0x($value), 0, 64), 64, '0', STR_PAD_LEFT);
    }

    private function decode_bytes32_array(string $raw): array
    {
        $hex = $this->strip_0x($raw);
        if (strlen($hex) < 128) {
            return [];
        }
        $offset = hexdec(substr($hex, 0, 64)) * 2;
        $length = hexdec(substr($hex, $offset, 64));
        $items = [];
        $cursor = $offset + 64;
        for ($i = 0; $i < $length; $i++) {
            $items[] = '0x' . substr($hex, $cursor + ($i * 64), 64);
        }
        return $items;
    }

    private function decode_tuple(string $raw, array $types): array
    {
        $hex = $this->strip_0x($raw);
        $values = [];
        foreach ($types as $index => $type) {
            $word = substr($hex, $index * 64, 64);
            if ($type === 'string' || $type === 'bytes') {
                $values[] = $this->decode_dynamic_at($hex, hexdec($word) * 2, $type);
            } elseif ($type === 'address') {
                $values[] = '0x' . substr($word, 24);
            } else {
                $values[] = hexdec($word);
            }
        }
        return $values;
    }

    private function decode_abi_value(string $raw, string $type)
    {
        $hex = $this->strip_0x($raw);
        if ($type === 'string' || $type === 'bytes') {
            return $this->decode_dynamic_at($hex, hexdec(substr($hex, 0, 64)) * 2, $type);
        }
        return null;
    }

    private function decode_dynamic_at(string $hex, int $offset, string $type)
    {
        $length = hexdec(substr($hex, $offset, 64));
        $data = substr($hex, $offset + 64, $length * 2);
        if ($type === 'bytes') {
            return '0x' . $data;
        }
        return (string) hex2bin($data);
    }

    private function decode_token_uri_json(string $raw): array
    {
        if (!$this->starts_with($raw, 'data:application/json;base64,')) {
            return [];
        }
        $json = base64_decode(substr($raw, strlen('data:application/json;base64,')));
        $decoded = json_decode((string) $json, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function read_uint_be(string $bytes): string
    {
        $hex = bin2hex($bytes);
        if (function_exists('gmp_init')) {
            return gmp_strval(gmp_init($hex, 16), 10);
        }
        return (string) hexdec($hex);
    }

    private function decimal_to_hex(string $decimal): string
    {
        $decimal = preg_replace('/[^0-9]/', '', $decimal) ?: '0';
        if (function_exists('gmp_init')) {
            return gmp_strval(gmp_init($decimal, 10), 16);
        }

        $hex = '';
        while ($decimal !== '0') {
            $quotient = '';
            $remainder = 0;
            $length = strlen($decimal);
            for ($i = 0; $i < $length; $i++) {
                $number = $remainder * 10 + (int) $decimal[$i];
                $digit = intdiv($number, 16);
                $remainder = $number % 16;
                if ($quotient !== '' || $digit > 0) {
                    $quotient .= (string) $digit;
                }
            }
            $hex = dechex($remainder) . $hex;
            $decimal = $quotient === '' ? '0' : $quotient;
        }

        return $hex ?: '0';
    }

    private function strip_0x(string $value): string
    {
        return $this->starts_with($value, '0x') ? substr($value, 2) : $value;
    }

    private function kt1_from_hash(string $hash): string
    {
        return $this->base58check_encode(chr(2) . chr(90) . chr(121) . $hash);
    }

    private function base58check_encode(string $payload): string
    {
        $checksum = substr(hash('sha256', hash('sha256', $payload, true), true), 0, 4);
        return $this->base58_encode($payload . $checksum);
    }

    private function base58_encode(string $bytes): string
    {
        $alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
        $digits = [0];
        $length = strlen($bytes);

        for ($i = 0; $i < $length; $i++) {
            $carry = ord($bytes[$i]);
            $digits_count = count($digits);
            for ($j = 0; $j < $digits_count; $j++) {
                $carry += $digits[$j] << 8;
                $digits[$j] = $carry % 58;
                $carry = intdiv($carry, 58);
            }
            while ($carry > 0) {
                $digits[] = $carry % 58;
                $carry = intdiv($carry, 58);
            }
        }

        $result = '';
        for ($i = 0; $i < $length && $bytes[$i] === "\\x00"; $i++) {
            $result .= $alphabet[0];
        }
        for ($i = count($digits) - 1; $i >= 0; $i--) {
            $result .= $alphabet[$digits[$i]];
        }
        return $result;
    }

    private function starts_with(string $value, string $prefix): bool
    {
        return substr($value, 0, strlen($prefix)) === $prefix;
    }

    private function contains(string $value, string $needle): bool
    {
        return $needle === '' || strpos($value, $needle) !== false;
    }
}
