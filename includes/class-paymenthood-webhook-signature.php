<?php

defined( 'ABSPATH' ) || exit;

/**
 * The signature PaymentHood puts on every webhook, as the Standard Webhooks
 * specification has it: the headers webhook-id and webhook-timestamp, and
 * webhook-signature with "v1," and the base64 of the HMAC-SHA256 of
 * "{id}.{timestamp}.{body}", made with the app's signing secret.
 *
 * Pure: it reads no request, no setting and no clock, so the checks in tests/
 * run it without WordPress.
 */
final class PaymentHood_Webhook_Signature
{
    /**
     * How far a webhook's time may be from the store's clock, either way, in seconds.
     */
    public const TOLERANCE_SECONDS = 300;

    private const SECRET_PREFIX = 'whsec_';

    /**
     * The three headers of the signature, each null where the request has none:
     * by $_SERVER's names, and by getallheaders()'s, in any case, where $_SERVER
     * lacks one.
     *
     * @param array $server      $_SERVER, unslashed.
     * @param array $all_headers What getallheaders() returned, or an empty array.
     * @return array{id: ?string, timestamp: ?string, signature: ?string}
     */
    public static function read_headers(array $server, array $all_headers): array
    {
        $headers = array();

        foreach (array('id', 'timestamp', 'signature') as $part) {
            $server_key = 'HTTP_WEBHOOK_' . strtoupper($part);

            $headers[$part] = isset($server[$server_key]) && is_string($server[$server_key])
                ? $server[$server_key]
                : self::find_header($all_headers, 'webhook-' . $part);
        }

        return $headers;
    }

    /**
     * Whether a webhook is signed with the app's signing secret.
     *
     * Every v1 entry of the signature header is compared, in constant time; the
     * entries of other versions are left out.
     *
     * @param string      $raw_body  The body exactly as read from php://input: JSON
     *                               decoded and encoded again has other bytes.
     * @param string|null $id        The webhook-id header.
     * @param string|null $timestamp The webhook-timestamp header.
     * @param string|null $signature The webhook-signature header.
     * @param string      $secret    The app's signing secret, as the connect stored it.
     * @param int         $now       The store's clock, in Unix seconds.
     * @param int|null    $clock_difference Set, once the webhook's time is read, to $now
     *                               minus that time: positive when the webhook's time
     *                               is behind the store's clock.
     * @return string 'valid', or why not: 'missing', 'malformed', 'outside_window' or 'mismatch'.
     */
    public static function verify(
        string $raw_body,
        ?string $id,
        ?string $timestamp,
        ?string $signature,
        string $secret,
        int $now,
        ?int &$clock_difference = null
    ): string {
        $clock_difference = null;

        if (self::is_blank($id) || self::is_blank($timestamp) || self::is_blank($signature)) {
            return 'missing';
        }

        $presented = self::read_v1_signatures($signature);

        if (preg_match('/^[0-9]{1,12}$/D', $timestamp) !== 1 || $presented === array()) {
            return 'malformed';
        }

        $clock_difference = $now - (int) $timestamp;

        if (abs($clock_difference) > self::TOLERANCE_SECONDS) {
            return 'outside_window';
        }

        // An empty secret is no key: anybody can sign with it.
        if ($secret === '') {
            return 'mismatch';
        }

        $expected = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $raw_body, self::get_key($secret), true));
        $matched = false;

        // Every entry is compared, the one that matches too, so the time taken does
        // not tell which one it was.
        foreach ($presented as $candidate) {
            $matched = hash_equals($expected, $candidate) || $matched;
        }

        return $matched ? 'valid' : 'mismatch';
    }

    /**
     * The key PaymentHood signs with for a secret, read as its server reads one
     * (WebhookSigningSecrets.GetStandardKey): without "whsec_" before it, the bytes
     * the secret stands for in base64, or in base64url as older secrets are. A
     * secret that is neither, or that stands for no bytes, is its own text,
     * "whsec_" included.
     */
    public static function get_key(string $secret): string
    {
        $encoded = str_starts_with($secret, self::SECRET_PREFIX) ? substr($secret, strlen(self::SECRET_PREFIX)) : $secret;
        $encoded = strtr($encoded, '-_', '+/');
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $key = base64_decode($encoded, true);

        return is_string($key) && $key !== '' ? $key : $secret;
    }

    /**
     * The v1 signatures of a webhook-signature header. Its entries are separated
     * by spaces, each "<version>,<base64>"; an entry of another version, or a v1
     * entry that is not the base64 of an HMAC-SHA256, is left out.
     *
     * @return string[]
     */
    private static function read_v1_signatures(string $header): array
    {
        $signatures = array();

        foreach (preg_split('/\s+/', trim($header), -1, PREG_SPLIT_NO_EMPTY) ?: array() as $entry) {
            if (preg_match('/^v1,([A-Za-z0-9+\/]{43}=)$/D', $entry, $match) === 1) {
                $signatures[] = $match[1];
            }
        }

        return $signatures;
    }

    /**
     * A header's value from getallheaders(), whose names come in any case.
     */
    private static function find_header(array $headers, string $name): ?string
    {
        foreach ($headers as $header_name => $value) {
            if (is_string($value) && strtolower((string) $header_name) === $name) {
                return $value;
            }
        }

        return null;
    }

    private static function is_blank(?string $value): bool
    {
        return $value === null || trim($value) === '';
    }
}
