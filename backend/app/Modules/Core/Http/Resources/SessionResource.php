<?php

namespace App\Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * A row of the sessions tab of S1-07: the hash of the session id (the id itself never leaves the
 * server), the browser and system read from the user agent, the IP, the last activity (UTC, ISO
 * 8601) and whether it is the session of this request.
 *
 * @property array{id: string, user_agent: ?string, ip_address: ?string, last_activity: int, is_current: bool} $resource
 */
final class SessionResource extends JsonResource
{
    /** First match wins: Edge and Opera also name Chrome, and Chrome also names Safari. */
    private const BROWSERS = ['Edg/' => 'Edge', 'EdgiOS/' => 'Edge', 'OPR/' => 'Opera', 'Firefox/' => 'Firefox', 'FxiOS/' => 'Firefox',
        'Chrome/' => 'Chrome', 'CriOS/' => 'Chrome', 'Safari/' => 'Safari'];

    /** iPhones and Android phones also name Mac OS X and Linux; an iPad since iPadOS 13 says Macintosh and reads as macOS. */
    private const SYSTEMS = ['iPhone' => 'iOS', 'iPad' => 'iOS', 'Android' => 'Android', 'CrOS' => 'ChromeOS', 'Windows' => 'Windows',
        'Mac OS X' => 'macOS', 'Linux' => 'Linux'];

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource['id'],
            'device' => self::device($this->resource['user_agent']),
            'ip_address' => $this->resource['ip_address'],
            'last_activity' => Carbon::createFromTimestampUTC($this->resource['last_activity'])->toIso8601ZuluString(),
            'is_current' => $this->resource['is_current'],
        ];
    }

    /** "Browser · System" from the user agent, either part left out when unknown; null when both are. */
    public static function device(?string $agent): ?string
    {
        $find = fn (array $names) => collect($names)->first(fn (string $name, string $mark) => str_contains((string) $agent, $mark));
        $parts = array_filter([$find(self::BROWSERS), $find(self::SYSTEMS)]);

        return $parts === [] ? null : implode(' · ', $parts);
    }
}
