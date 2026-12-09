<?php

namespace App\Services;

use App\Models\SeoProperty;
use Illuminate\Support\Facades\Http;
use Throwable;

class RobotsAndAiCrawlerService
{
    /**
     * Search engine crawlers tracked under RFC 9309 rules.
     *
     * @var array<int, string>
     */
    public const SEARCH_BOTS = ['*', 'Googlebot', 'Bingbot'];

    /**
     * Major AI crawlers audited separately on /robots.txt.
     *
     * @var array<int, string>
     */
    public const AI_BOTS = [
        'GPTBot',
        'OAI-SearchBot',
        'ClaudeBot',
        'anthropic-ai',
        'PerplexityBot',
        'Google-Extended',
        'Bytespider',
        'CCBot',
    ];

    /**
     * Audit domain /robots.txt (RFC 9309), AI crawler matrix, and /llms.txt presence.
     *
     * @return array{
     *     robots_url: string,
     *     robots_http_status: int|null,
     *     robots_hash: string|null,
     *     has_llms_txt: bool,
     *     llms_txt_status: int|null,
     *     llms_txt_url: string,
     *     llms_txt_excerpt: string|null,
     *     bots: array<string, array{status: string, detail: string|null, group: string}>,
     *     googlebot_allowed: bool,
     *     googlebot_detail: string|null
     * }
     */
    public function auditDomainAccess(string $targetUrl): array
    {
        $parts = parse_url(trim($targetUrl));
        if (! is_array($parts) || empty($parts['host'])) {
            return $this->defaultResult($targetUrl);
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $origin = sprintf('%s://%s%s', $scheme, $host, $port);

        $path = (string) (($parts['path'] ?? '') !== '' ? $parts['path'] : '/');
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '';
        $pathWithQuery = $path.$query;

        $robotsUrl = $origin.'/robots.txt';
        $llmsUrl = $origin.'/llms.txt';

        $robotsStatus = null;
        $robotsBody = '';

        try {
            $robotsRes = Http::timeout(8)
                ->connectTimeout(5)
                ->withoutVerifying()
                ->withHeaders(['User-Agent' => 'ArdataSeoMonitor/1.0 (+RFC9309 Audit)'])
                ->get($robotsUrl);

            $robotsStatus = $robotsRes->status();
            $robotsBody = (string) $robotsRes->body();
        } catch (Throwable) {
            $robotsStatus = null;
        }

        $llmsStatus = null;
        $hasLlmsTxt = false;
        $llmsExcerpt = null;

        try {
            $llmsRes = Http::timeout(6)
                ->connectTimeout(4)
                ->withoutVerifying()
                ->withHeaders(['User-Agent' => 'ArdataSeoMonitor/1.0'])
                ->get($llmsUrl);

            $llmsStatus = $llmsRes->status();
            $rawLlms = trim((string) $llmsRes->body());
            if ($llmsStatus >= 200 && $llmsStatus < 300 && $rawLlms !== '' && ! str_starts_with(strtolower($rawLlms), '<!doctype html') && ! str_starts_with(strtolower($rawLlms), '<html')) {
                $hasLlmsTxt = true;
                $llmsExcerpt = mb_substr(preg_replace('/\s+/', ' ', $rawLlms) ?? $rawLlms, 0, 200);
            }
        } catch (Throwable) {
            $llmsStatus = null;
        }

        $robotsHash = ($robotsStatus !== null && $robotsStatus >= 200 && $robotsStatus < 400 && trim($robotsBody) !== '')
            ? hash('sha256', trim($robotsBody))
            : null;

        if ($robotsStatus !== null && $robotsStatus >= 500) {
            $bots = [];
            foreach (self::SEARCH_BOTS as $bot) {
                $bots[$bot] = [
                    'status' => 'blocked',
                    'detail' => sprintf('robots.txt mengembalikan HTTP %d (akses ditahan crawler).', $robotsStatus),
                    'group' => 'search',
                ];
            }
            foreach (self::AI_BOTS as $bot) {
                $bots[$bot] = [
                    'status' => 'blocked',
                    'detail' => sprintf('robots.txt mengembalikan HTTP %d.', $robotsStatus),
                    'group' => 'ai',
                ];
            }

            return [
                'robots_url' => $robotsUrl,
                'robots_http_status' => $robotsStatus,
                'robots_hash' => null,
                'has_llms_txt' => $hasLlmsTxt,
                'llms_txt_status' => $llmsStatus,
                'llms_txt_url' => $llmsUrl,
                'llms_txt_excerpt' => $llmsExcerpt,
                'bots' => $bots,
                'googlebot_allowed' => false,
                'googlebot_detail' => sprintf('robots.txt mengembalikan HTTP %d (crawler menahan akses).', $robotsStatus),
            ];
        }

        $bots = $this->evaluateBotsMatrix($robotsBody, $pathWithQuery);
        $googleEntry = $bots['Googlebot'] ?? ['status' => 'allowed', 'detail' => null];

        return [
            'robots_url' => $robotsUrl,
            'robots_http_status' => $robotsStatus,
            'robots_hash' => $robotsHash,
            'has_llms_txt' => $hasLlmsTxt,
            'llms_txt_status' => $llmsStatus,
            'llms_txt_url' => $llmsUrl,
            'llms_txt_excerpt' => $llmsExcerpt,
            'bots' => $bots,
            'googlebot_allowed' => $googleEntry['status'] !== 'blocked',
            'googlebot_detail' => $googleEntry['status'] === 'blocked' ? $googleEntry['detail'] : null,
        ];
    }

    /**
     * Sync domain robots.txt & AI crawler snapshot onto an SeoProperty and report newly blocked bots.
     *
     * @return array{
     *     snapshot: array<string, mixed>,
     *     hash_changed: bool,
     *     newly_blocked_bots: array<int, string>
     * }
     */
    public function syncPropertySnapshot(SeoProperty $property, ?string $targetUrl = null): array
    {
        $previousSnapshot = is_array($property->robots_txt_snapshot) ? $property->robots_txt_snapshot : null;
        $previousHash = $property->robots_txt_hash;

        $audit = $this->auditDomainAccess($targetUrl ?: $property->base_url);
        $newSnapshot = [
            'robots_url' => $audit['robots_url'],
            'robots_http_status' => $audit['robots_http_status'],
            'has_llms_txt' => $audit['has_llms_txt'],
            'llms_txt_status' => $audit['llms_txt_status'],
            'llms_txt_url' => $audit['llms_txt_url'],
            'llms_txt_excerpt' => $audit['llms_txt_excerpt'],
            'bots' => $audit['bots'],
        ];

        $hashChanged = $previousHash !== null
            && $audit['robots_hash'] !== null
            && $previousHash !== $audit['robots_hash'];

        $newlyBlocked = $this->extractNewlyBlockedBots($previousSnapshot, $newSnapshot);

        $property->update([
            'robots_txt_hash' => $audit['robots_hash'],
            'robots_txt_snapshot' => $newSnapshot,
            'robots_checked_at' => now(),
        ]);

        return [
            'snapshot' => $newSnapshot,
            'hash_changed' => $hashChanged,
            'newly_blocked_bots' => $newlyBlocked,
        ];
    }

    /**
     * Evaluate all search engine and AI crawler permissions on a robots.txt string.
     *
     * @return array<string, array{status: string, detail: string|null, group: string}>
     */
    public function evaluateBotsMatrix(string $robotsTxt, string $pathWithQuery): array
    {
        $groups = $this->parseRobotsGroups($robotsTxt);
        $matrix = [];

        foreach (self::SEARCH_BOTS as $bot) {
            $eval = $this->evaluateAgentFromGroups($groups, $bot, $pathWithQuery, true);
            $matrix[$bot] = [
                'status' => $eval['status'],
                'detail' => $eval['detail'],
                'group' => 'search',
            ];
        }

        foreach (self::AI_BOTS as $bot) {
            $eval = $this->evaluateAgentFromGroups($groups, $bot, $pathWithQuery, false);
            $matrix[$bot] = [
                'status' => $eval['status'],
                'detail' => $eval['detail'],
                'group' => 'ai',
            ];
        }

        return $matrix;
    }

    /**
     * Pure RFC 9309 evaluator returning boolean + reason for a specific User-agent (e.g. Googlebot).
     *
     * @return array{allowed: bool, detail: string|null}
     */
    public function evaluateForAgent(string $robotsTxt, string $pathWithQuery, string $agent = 'Googlebot'): array
    {
        $groups = $this->parseRobotsGroups($robotsTxt);
        $res = $this->evaluateAgentFromGroups($groups, $agent, $pathWithQuery, true);

        return [
            'allowed' => $res['status'] !== 'blocked',
            'detail' => $res['status'] === 'blocked' ? $res['detail'] : null,
        ];
    }

    /**
     * Detect which monitored bots transitioned into "blocked" compared to the previous snapshot.
     *
     * @param  array<string, mixed>|null  $previousSnapshot
     * @param  array<string, mixed>  $newSnapshot
     * @return array<int, string>
     */
    public function extractNewlyBlockedBots(?array $previousSnapshot, array $newSnapshot): array
    {
        $prevBots = is_array($previousSnapshot['bots'] ?? null) ? $previousSnapshot['bots'] : null;
        $newBots = is_array($newSnapshot['bots'] ?? null) ? $newSnapshot['bots'] : [];

        if ($prevBots === null) {
            return [];
        }

        $newlyBlocked = [];
        foreach ($newBots as $botName => $info) {
            $newStatus = (string) ($info['status'] ?? 'unspecified');
            $prevStatus = (string) ($prevBots[$botName]['status'] ?? 'unspecified');
            if ($newStatus === 'blocked' && $prevStatus !== 'blocked') {
                $newlyBlocked[] = (string) $botName;
            }
        }

        return $newlyBlocked;
    }

    /**
     * Parse RFC 9309 User-agent groups and Allow/Disallow rules.
     *
     * @return array<int, array{agents: array<int, string>, rules: array<int, array{type: string, pattern: string}>, has_empty_disallow: bool}>
     */
    protected function parseRobotsGroups(string $robotsTxt): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $robotsTxt) ?: [];
        $groups = [];
        $currentAgents = [];
        $currentRules = [];
        $hasEmptyDisallow = false;
        $seenRuleInGroup = false;

        foreach ($lines as $rawLine) {
            $commentPos = strpos($rawLine, '#');
            $cleanLine = trim($commentPos !== false ? substr($rawLine, 0, $commentPos) : $rawLine);

            if ($cleanLine === '' || ! str_contains($cleanLine, ':')) {
                continue;
            }

            [$directiveRaw, $valueRaw] = explode(':', $cleanLine, 2);
            $directive = strtolower(trim($directiveRaw));
            $value = trim($valueRaw);

            if ($directive === 'user-agent') {
                if ($seenRuleInGroup && $currentAgents !== []) {
                    $groups[] = [
                        'agents' => $currentAgents,
                        'rules' => $currentRules,
                        'has_empty_disallow' => $hasEmptyDisallow,
                    ];
                    $currentAgents = [];
                    $currentRules = [];
                    $hasEmptyDisallow = false;
                    $seenRuleInGroup = false;
                }

                $agent = strtolower($value);
                if ($agent !== '') {
                    $currentAgents[] = $agent;
                }

                continue;
            }

            if (in_array($directive, ['allow', 'disallow'], true) && $currentAgents !== []) {
                $seenRuleInGroup = true;
                if ($directive === 'disallow' && $value === '') {
                    $hasEmptyDisallow = true;

                    continue;
                }

                $currentRules[] = [
                    'type' => $directive,
                    'pattern' => $value,
                ];
            }
        }

        if ($currentAgents !== []) {
            $groups[] = [
                'agents' => $currentAgents,
                'rules' => $currentRules,
                'has_empty_disallow' => $hasEmptyDisallow,
            ];
        }

        return $groups;
    }

    /**
     * Evaluate rules for a single agent against parsed groups with RFC 9309 longest-match precedence.
     *
     * @param  array<int, array{agents: array<int, string>, rules: array<int, array{type: string, pattern: string}>, has_empty_disallow: bool}>  $groups
     * @return array{status: string, detail: string|null}
     */
    protected function evaluateAgentFromGroups(array $groups, string $agentName, string $pathWithQuery, bool $isSearchBot): array
    {
        $targetLower = strtolower($agentName);
        $explicitRules = [];
        $hasExplicitGroup = false;
        $explicitEmptyDisallow = false;
        $wildcardRules = [];
        $hasWildcardGroup = false;

        foreach ($groups as $group) {
            if ($targetLower !== '*' && in_array($targetLower, $group['agents'], true)) {
                $hasExplicitGroup = true;
                array_push($explicitRules, ...$group['rules']);
                if ($group['has_empty_disallow']) {
                    $explicitEmptyDisallow = true;
                }
            } elseif (in_array('*', $group['agents'], true)) {
                $hasWildcardGroup = true;
                array_push($wildcardRules, ...$group['rules']);
            }
        }

        $activeRules = $hasExplicitGroup ? $explicitRules : ($hasWildcardGroup ? $wildcardRules : []);
        $bestMatch = $this->findBestRuleMatch($activeRules, $pathWithQuery);

        if ($bestMatch !== null && $bestMatch['type'] === 'disallow') {
            return [
                'status' => 'blocked',
                'detail' => $hasExplicitGroup
                    ? sprintf('Diblokir oleh robots.txt (Disallow: %s).', $bestMatch['pattern'])
                    : sprintf('Diblokir oleh aturan * pada robots.txt (Disallow: %s).', $bestMatch['pattern']),
            ];
        }

        if ($hasExplicitGroup) {
            return [
                'status' => 'allowed',
                'detail' => $bestMatch
                    ? sprintf('Allow: %s', $bestMatch['pattern'])
                    : ($explicitEmptyDisallow ? 'Diizinkan eksplisit (Disallow kosong)' : 'Diizinkan oleh grup bot'),
            ];
        }

        if ($isSearchBot) {
            return [
                'status' => $hasWildcardGroup || $groups === [] ? 'allowed' : 'unspecified',
                'detail' => $bestMatch ? sprintf('Allow via *: %s', $bestMatch['pattern']) : null,
            ];
        }

        return [
            'status' => 'unspecified',
            'detail' => 'Belum diatur secara eksplisit di robots.txt',
        ];
    }

    /**
     * @param  array<int, array{type: string, pattern: string}>  $rules
     * @return array{type: string, pattern: string, len: int}|null
     */
    protected function findBestRuleMatch(array $rules, string $pathWithQuery): ?array
    {
        $bestMatch = null;
        foreach ($rules as $rule) {
            $pattern = $rule['pattern'];
            if ($pattern === '' || ! $this->matchesRobotsPattern($pattern, $pathWithQuery)) {
                continue;
            }

            $patternLen = strlen($pattern);
            if (
                $bestMatch === null
                || $patternLen > $bestMatch['len']
                || ($patternLen === $bestMatch['len'] && $rule['type'] === 'allow')
            ) {
                $bestMatch = [
                    'type' => $rule['type'],
                    'pattern' => $pattern,
                    'len' => $patternLen,
                ];
            }
        }

        return $bestMatch;
    }

    protected function matchesRobotsPattern(string $pattern, string $pathWithQuery): bool
    {
        $endsWithDollar = str_ends_with($pattern, '$');
        $raw = $endsWithDollar ? substr($pattern, 0, -1) : $pattern;

        $segments = explode('*', $raw);
        $escapedSegments = array_map(
            static fn (string $seg): string => preg_quote($seg, '#'),
            $segments
        );
        $regex = '#^'.implode('.*', $escapedSegments).($endsWithDollar ? '$' : '').'#';

        return preg_match($regex, $pathWithQuery) === 1;
    }

    /**
     * @return array{
     *     robots_url: string,
     *     robots_http_status: null,
     *     robots_hash: null,
     *     has_llms_txt: false,
     *     llms_txt_status: null,
     *     llms_txt_url: string,
     *     llms_txt_excerpt: null,
     *     bots: array<string, array{status: string, detail: null, group: string}>,
     *     googlebot_allowed: true,
     *     googlebot_detail: null
     * }
     */
    protected function defaultResult(string $targetUrl): array
    {
        $bots = [];
        foreach (self::SEARCH_BOTS as $bot) {
            $bots[$bot] = ['status' => 'unspecified', 'detail' => null, 'group' => 'search'];
        }
        foreach (self::AI_BOTS as $bot) {
            $bots[$bot] = ['status' => 'unspecified', 'detail' => null, 'group' => 'ai'];
        }

        return [
            'robots_url' => rtrim($targetUrl, '/').'/robots.txt',
            'robots_http_status' => null,
            'robots_hash' => null,
            'has_llms_txt' => false,
            'llms_txt_status' => null,
            'llms_txt_url' => rtrim($targetUrl, '/').'/llms.txt',
            'llms_txt_excerpt' => null,
            'bots' => $bots,
            'googlebot_allowed' => true,
            'googlebot_detail' => null,
        ];
    }
}
