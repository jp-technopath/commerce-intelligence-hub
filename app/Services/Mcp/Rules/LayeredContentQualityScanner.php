<?php

declare(strict_types=1);

namespace App\Services\Mcp\Rules;

/**
 * Deterministic 6-layer advisory spelling and content-quality scanner.
 *
 * Uses a permissively licensed SCOWL Level-60 American English lexicon derived
 * from Ubuntu's `wamerican` (`/usr/share/dict/american-english`; notice preserved in
 * `resources/data/LICENSE-scowl-wordlist.txt`), indexed by 3-character prefix string
 * buckets (~1.1 MB PHP memory overhead) layered underneath protected product
 * identifiers, mechanical/technical vocabulary, configurable industry profiles,
 * approved brands, and customer terminology.
 *
 * Contextual grammar, prose tone, and natural-language rewriting remain the
 * responsibility of the connected AI client; all Forge findings here are strictly advisory.
 */
class LayeredContentQualityScanner
{
    /**
     * Built-in general mechanical/ecommerce technical vocabulary protected across customers.
     *
     * @var list<string>
     */
    private const BASE_TECHNICAL_VOCABULARY = [
        'synchro', 'synchros', 'synchronizer', 'synchronizers',
        'mainshaft', 'countershaft', 'inputshaft', 'outputshaft', 'tailhousing', 'bellhousing',
        'detent', 'detents', 'sprag', 'sprags', 'shim', 'shims', 'circlip', 'circlips',
        'spline', 'splines', 'splined', 'bushing', 'bushings', 'bearing', 'bearings',
        'preload', 'chamfer', 'chamfered', 'backlash', 'endplay', 'runout',
        'overdrive', 'transaxle', 'gearset', 'gearsets', 'gearing', 'gearings',
        'planetary', 'solenoid', 'solenoids', 'modulator', 'governor', 'accumulators',
        'lockup', 'converter', 'flywheel', 'flexplate', 'stator', 'stators',
        'slinger', 'slingers', 'pinless', 'toleranced', 'resizes',
        'o-ring', 'o-rings', 'oring', 'orings', 'gasket', 'gaskets', 'seals', 'snapring', 'washers', 'thrust',
        'frictions', 'frictional', 'steels', 'turbo',
        'oem', 'nos', 'sku', 'skus', 'psi', 'rpm', 'mph', 'cnc', 'abs', 'efi', 'ecu', 'tcm',
        'spd', 'hsg', 'ext', 'dia', 'cyl', 'comp', 'assy', 'pkg', 'qty', 'incl', 'approx', 'std', 'hd',
        'nsf', 'fda', 'iso', 'din', 'sae', 'unc', 'unf', 'npt', 'metric',
        'rebuild', 'master', 'deluxe', 'kit', 'kits', 'assembly', 'assemblies',
        'html', 'css', 'seo', 'url', 'urls', 'pagebuilder', 'storefront', 'wishlist',
        'unboxed', 'rebuilt', 'remanufactured', 'aftermarket', 'fitment', 'interchange',
    ];

    /**
     * Industry vertical lexicons activated solely by customer config (`rules.spelling_and_quality_rules.industry_vertical`).
     *
     * @var array<string, list<string>>
     */
    private const INDUSTRY_PROFILES = [
        'automotive_drivetrain' => [
            'chevy', 'chevrolet', 'gmc', 'gms', 'amc', 'pontiac', 'oldsmobile', 'buick', 'cadillac', 'camaro', 'firebird',
            'corvette', 'chevelle', 'nova', 'impala', 'caprice', 'blazer', 'suburban', 'tahoe', 'silverado', 'camaros',
            'escalade', 'savana', 'toronado', 'delmont', 'lemans', 'prix', 'deville', 'seville', 'eldorado',
            'cutlass', 'bonneville', 'camino', 'bel', 'gran', 'corniche', 'torino', 'fury', 'millenia',
            'mustang', 'bronco', 'thunderbird', 'cougar', 'galaxie', 'fairlane', 'ranchero', 'explorer', 'ranger',
            'jeep', 'cj', 'wrangler', 'cherokee', 'wagoneer', 'gladiator', 'comanche',
            'mopar', 'chrysler', 'dodge', 'plymouth', 'dakota', 'durango', 'charger', 'challenger', 'barracuda',
            'nissan', 'datsun', 'toyota', 'mazda', 'isuzu', 'subaru', 'honda', 'mitsubishi',
            'tremec', 'borg', 'warner', 'borgwarner', 'new', 'process', 'venture', 'muncie', 'saginaw',
            'getrag', 'aisin', 'allison', 'zf', 'dana', 'spicer', 'eaton', 'rockford', 'sonnax',
            'transtec', 'raybestos', 'alto', 'kolene', 'kevlar', 'exedy', 'luk', 'timken', 'koyo', 'nachi',
            'hydramatic', 'hydra-matic', 'powerglide', 'turboglide', 'torqueflite', 'th350', 'th400', '4wd', '2wd', 'awd', 'rwd', 'fwd',
            'worldclass', 'non-world', 'positraction', 'trac-lok', 'trac', 'posi', 'pinion', 'ring', 'spider',
            'shift', 'shifter', 'fork', 'forks', 'blocker', 'strut', 'struts', 'key', 'keys', 'slider',
            'case', 'cases', 'housing', 'extension', 'adaptor', 'adapter', 'retainer', 'pilot', 'throwout',
            'clutch', 'pressure', 'disc', 'transfer', 'drop', 'yoke', 'flange', 'speedo', 'speedometer',
            'crossmember', 'mounts', 'linkage', 'cable', 'dipstick', 'pan', 'filter', 'cooler', 'valvebody',
        ],
    ];

    /**
     * Compact 3-character prefix string buckets for ~73k SCOWL English words (~1.0 MB PHP heap).
     *
     * @var array<string, string>|null
     */
    private static ?array $prefixBuckets = null;

    /**
     * Request-scoped memoization of distance-1 spelling suggestions keyed by lowercase typo token.
     *
     * @var array<string, list<string>>
     */
    private static array $suggestionMemo = [];

    /**
     * Scan product content fields deterministically across all 6 layers.
     *
     * @param  array<string, string>  $textFields  Map of fieldName => raw or HTML content
     * @param  array<string, mixed>  $productContext  sku, child_skus
     * @param  array<string, mixed>  $rules
     * @return list<array<string, mixed>>
     */
    public function scanFields(array $textFields, array $productContext, array $rules): array
    {
        $qualityCfg = is_array($rules['spelling_and_quality_rules'] ?? null) ? $rules['spelling_and_quality_rules'] : [];
        if (empty($qualityCfg['enabled'])) {
            return [];
        }

        $protectedSet = $this->buildProtectedTokenSet($productContext, $rules, $qualityCfg);
        $advisories = [];

        foreach ($textFields as $field => $rawContent) {
            if (! is_string($rawContent) || trim($rawContent) === '') {
                continue;
            }

            $visibleText = $this->extractVisibleText($rawContent);
            if ($visibleText === '') {
                continue;
            }

            if (preg_match_all('/[A-Za-z0-9][A-Za-z0-9\'\-\x{2019}]*/u', $visibleText, $matches) <= 0) {
                continue;
            }

            $seenInField = [];
            foreach ($matches[0] as $rawToken) {
                $token = trim($rawToken, "-\x27\xE2\x80\x99");
                if ($token === '' || isset($seenInField[strtolower($token)])) {
                    continue;
                }

                // Layer 1: Protected identifiers (digits, SKUs, ALL-CAPS acronyms/codes, short <=2 chars).
                if ($this->isLayer1ProtectedIdentifier($token, $protectedSet)) {
                    continue;
                }

                // Strip possessive `'s` or `’s` before dictionary check.
                $baseToken = (string) preg_replace('/(?:\x27|\x{2019})s$/iu', '', $token);
                if (str_contains($baseToken, "'") || str_contains($baseToken, "\u{2019}")) {
                    $lowerContraction = strtolower($baseToken);
                    if (in_array($lowerContraction, ["don't", "doesn't", "didn't", "won't", "can't", "isn't", "aren't", "wasn't", "weren't", "hasn't", "haven't", "it's", "that's", "you're", "we're", "they're", "there's", "what's", "here's"], true)) {
                        continue;
                    }
                }

                // Hyphenated word handling: pass if full hyphenated word or all >=2-char segments are recognized.
                if (str_contains($baseToken, '-')) {
                    $segments = array_values(array_filter(explode('-', $baseToken), static fn (string $s): bool => $s !== ''));
                    if ($segments !== [] && $this->allSegmentsKnown($segments, $protectedSet)) {
                        continue;
                    }
                    foreach ($segments as $seg) {
                        if ($this->isKnownOrProtectedWord($seg, $protectedSet)) {
                            continue;
                        }
                        if (strlen($seg) >= 3 && preg_match('/^[A-Za-z]+$/', $seg) === 1 && ! preg_match('/^[A-Z]{2,10}$/', $seg)) {
                            $this->recordSpellingAdvisory($field, $seg, $protectedSet, $advisories, $seenInField);
                        }
                    }

                    continue;
                }

                if ($this->isKnownOrProtectedWord($baseToken, $protectedSet)) {
                    continue;
                }

                if (strlen($baseToken) >= 3 && preg_match('/^[A-Za-z]+$/', $baseToken) === 1) {
                    $this->recordSpellingAdvisory($field, $baseToken, $protectedSet, $advisories, $seenInField);
                }
            }
        }

        return $advisories;
    }

    /**
     * Benchmark helper returning internal memory/lexicon stats without mutating state.
     *
     * @return array{bucket_count: int, word_count: int, lexicon_file: string}
     */
    public static function lexiconStats(): array
    {
        $buckets = self::loadPrefixBuckets();
        $words = 0;
        foreach ($buckets as $str) {
            $words += max(0, substr_count($str, "\n") - 1);
        }

        return [
            'bucket_count' => count($buckets),
            'word_count' => $words,
            'lexicon_file' => self::lexiconPath(),
        ];
    }

    public static function resetCacheForBenchmark(): void
    {
        self::$prefixBuckets = null;
        self::$suggestionMemo = [];
    }

    /**
     * @param  array<string, mixed>  $productContext
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $qualityCfg
     * @return array<string, bool>
     */
    private function buildProtectedTokenSet(array $productContext, array $rules, array $qualityCfg): array
    {
        $words = self::BASE_TECHNICAL_VOCABULARY;

        $vertical = strtolower(trim((string) ($qualityCfg['industry_vertical'] ?? '')));
        if ($vertical !== '' && isset(self::INDUSTRY_PROFILES[$vertical])) {
            $words = array_merge($words, self::INDUSTRY_PROFILES[$vertical]);
        }

        // Layer 4: Approved brands (`competing_brands` + `approved_brands`).
        $termRules = is_array($rules['terminology_rules'] ?? null) ? $rules['terminology_rules'] : [];
        foreach (array_merge((array) ($termRules['competing_brands'] ?? []), (array) ($qualityCfg['approved_brands'] ?? [])) as $brand) {
            if (is_string($brand) && trim($brand) !== '') {
                foreach (preg_split('/[\s\/]+/', trim($brand)) ?: [] as $part) {
                    $words[] = strtolower($part);
                }
            }
        }

        // Layer 5: Customer custom words + preferred replacement targets.
        foreach ((array) ($qualityCfg['approved_custom_words'] ?? []) as $cw) {
            if (is_string($cw) && trim($cw) !== '') {
                $words[] = strtolower(trim($cw));
            }
        }
        foreach ((array) ($termRules['preferred_terms'] ?? []) as $prefer) {
            if (is_string($prefer) && trim($prefer) !== '') {
                foreach (preg_split('/\s+/', trim($prefer)) ?: [] as $pPart) {
                    $words[] = strtolower($pPart);
                }
            }
        }

        // Layer 1: Product SKU & Child SKU parts.
        $skuList = array_merge(
            [(string) ($productContext['sku'] ?? '')],
            array_map('strval', (array) ($productContext['child_skus'] ?? [])),
        );
        foreach ($skuList as $sku) {
            $trimmed = trim($sku);
            if ($trimmed === '') {
                continue;
            }
            $words[] = strtolower($trimmed);
            foreach (preg_split('/[^a-zA-Z0-9]+/', $trimmed) ?: [] as $sub) {
                if (strlen($sub) >= 2) {
                    $words[] = strtolower($sub);
                }
            }
        }

        $set = [];
        foreach ($words as $w) {
            $clean = strtolower(trim((string) $w));
            if ($clean !== '') {
                $set[$clean] = true;
            }
        }

        return $set;
    }

    private function extractVisibleText(string $rawContent): string
    {
        $noRawBlocks = (string) preg_replace('#<(?:style|script)\b[^>]*>.*?</(?:style|script)>#is', ' ', $rawContent);
        $spacedTags = str_replace('><', '> <', $noRawBlocks);
        $plain = html_entity_decode(strip_tags($spacedTags), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = str_replace("\u{00A0}", ' ', $plain);
        $plain = (string) preg_replace('#https?://\S+|\b\S+@\S+\.\S+\b#i', ' ', $plain);

        return trim($plain);
    }

    /**
     * @param  array<string, bool>  $protectedSet
     */
    private function isLayer1ProtectedIdentifier(string $token, array $protectedSet): bool
    {
        if (strlen($token) < 3 || strlen($token) > 28) {
            return true;
        }

        if (preg_match('/[0-9]/', $token) === 1) {
            return true;
        }

        if (preg_match('/^[A-Z]{2,10}$/', $token) === 1) {
            return true;
        }

        return isset($protectedSet[strtolower($token)]);
    }

    /**
     * @param  list<string>  $segments
     * @param  array<string, bool>  $protectedSet
     */
    private function allSegmentsKnown(array $segments, array $protectedSet): bool
    {
        foreach ($segments as $seg) {
            if (! $this->isKnownOrProtectedWord($seg, $protectedSet)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, bool>  $protectedSet
     */
    private function isKnownOrProtectedWord(string $token, array $protectedSet): bool
    {
        if (strlen($token) < 2 || preg_match('/[0-9]/', $token) === 1) {
            return true;
        }

        if (preg_match('/^[A-Z]{2,10}$/', $token) === 1) {
            return true;
        }

        $lower = strtolower($token);
        if (isset($protectedSet[$lower])) {
            return true;
        }

        if (preg_match('/^[a-z]{2,28}$/', $lower) !== 1) {
            return true;
        }

        return $this->inScowlLexicon($lower);
    }

    private function inScowlLexicon(string $lowerWord): bool
    {
        $len = strlen($lowerWord);
        if ($len < 2) {
            return true;
        }

        $buckets = self::loadPrefixBuckets();
        $prefix = $len === 2 ? "2:{$lowerWord}" : substr($lowerWord, 0, 3);
        if ($len === 2) {
            $prefix = '2:';
        }

        return isset($buckets[$prefix]) && str_contains($buckets[$prefix], "\n{$lowerWord}\n");
    }

    /**
     * Generate up to 3 bounded Damerau-Levenshtein distance-1 dictionary/protected candidates.
     *
     * @param  array<string, bool>  $protectedSet
     * @return list<string>
     */
    private function suggestCorrections(string $token, array $protectedSet): array
    {
        $lower = strtolower($token);
        $len = strlen($lower);
        $isCapitalized = ctype_upper($token[0]);

        if (isset(self::$suggestionMemo[$lower])) {
            $cached = self::$suggestionMemo[$lower];

            return $isCapitalized ? array_map(static fn (string $w): string => ucfirst($w), $cached) : $cached;
        }

        $candidates = [];
        if ($len < 3 || $len > 22) {
            return [];
        }

        $commonLetters = ['s' => true, 't' => true, 'r' => true, 'n' => true, 'l' => true, 'e' => true, 'a' => true, 'o' => true, 'i' => true, 'm' => true, 'c' => true, 'p' => true, 'b' => true, 'd' => true];
        $checkCandidate = function (string $cand, float $priority) use (&$candidates, $protectedSet): void {
            if (strlen($cand) >= 2 && (isset($protectedSet[$cand]) || $this->inScowlLexicon($cand))) {
                if (! isset($candidates[$cand]) || $priority < $candidates[$cand]) {
                    $candidates[$cand] = $priority;
                }
            }
        };

        // 0. Regular English pluralization (`assemblys` -> `assemblies`)
        if (str_ends_with($lower, 'ys') && $len >= 4) {
            $checkCandidate(substr($lower, 0, -2) . 'ies', 0.0);
        }

        // 1. Adjacent character transpositions (`idenitfy` -> `identify`, `transmisison` -> `transmission`).
        for ($i = 0; $i < $len - 1; $i++) {
            if ($lower[$i] === $lower[$i + 1]) {
                continue;
            }
            $transposed = substr($lower, 0, $i) . $lower[$i + 1] . $lower[$i] . substr($lower, $i + 2);
            $checkCandidate($transposed, 1.0);
        }

        // 2. Single-character substitution (`Cace` -> `Case`, `bottem` -> `bottom`, `Checy` -> `Chevy`).
        $topSubLetters = ['s' => 0.0, 't' => 0.05, 'r' => 0.08, 'c' => 0.1, 'd' => 0.12, 'l' => 0.14, 'm' => 0.16, 'n' => 0.18, 'e' => 0.2, 'a' => 0.2, 'o' => 0.2, 'i' => 0.2, 'p' => 0.22, 'b' => 0.24];
        for ($i = 0; $i < $len; $i++) {
            $origChar = $lower[$i];
            for ($c = 97; $c <= 122; $c++) {
                $ch = chr($c);
                if ($ch === $origChar) {
                    continue;
                }
                $sub = substr($lower, 0, $i) . $ch . substr($lower, $i + 1);
                $prio = $i === 0 ? 4.2 : (isset($topSubLetters[$ch]) ? 2.0 + $topSubLetters[$ch] : 2.9);
                $checkCandidate($sub, $prio);
            }
        }

        // 3. Single-character insertion (`Srew` -> `Screw`, `Wranger` -> `Wrangler`, `Camar` -> `Camaro`).
        for ($i = 0; $i <= $len; $i++) {
            for ($c = 97; $c <= 122; $c++) {
                $ch = chr($c);
                $ins = substr($lower, 0, $i) . $ch . substr($lower, $i);
                $prio = $i === 0 ? 3.5 : (isset($topSubLetters[$ch]) ? 2.15 + $topSubLetters[$ch] : 2.6);
                $checkCandidate($ins, $prio);
            }
        }

        // 4. Single-character deletion (avoid shortening 4-letter words like `Cace`->`Ace` or `Srew`->`Sew` ahead of same-length fixes).
        for ($i = 0; $i < $len; $i++) {
            $del = substr($lower, 0, $i) . substr($lower, $i + 1);
            $prio = strlen($del) <= 3 && $len >= 4 ? 5.5 : 3.2;
            $checkCandidate($del, $prio);
        }

        asort($candidates, SORT_NUMERIC);
        $top = array_slice(array_keys($candidates), 0, 5);
        if (count(self::$suggestionMemo) < 4096) {
            self::$suggestionMemo[$lower] = $top;
        }

        return $isCapitalized ? array_map(static fn (string $w): string => ucfirst($w), $top) : $top;
    }

    /**
     * @param  array<string, bool>  $protectedSet
     * @param  list<array<string, mixed>>  $advisories
     * @param  array<string, bool>  $seenInField
     */
    private function recordSpellingAdvisory(string $field, string $token, array $protectedSet, array &$advisories, array &$seenInField): void
    {
        $seenInField[strtolower($token)] = true;
        $suggestions = $this->suggestCorrections($token, $protectedSet);

        if ($suggestions === []) {
            return;
        }

        $suggestionText = implode(', ', $suggestions);
        $advisories[] = [
            'rule' => 'content_quality.spelling_advisory',
            'field' => $field,
            'token' => $token,
            'suggestions' => $suggestions,
            'message' => "Possible spelling error [{$token}] in [{$field}]; suggested correction(s): [{$suggestionText}] (advisory — review before proposing).",
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function loadPrefixBuckets(): array
    {
        if (self::$prefixBuckets !== null) {
            return self::$prefixBuckets;
        }

        $path = self::lexiconPath();
        $buckets = [];

        if (is_file($path)) {
            $handle = fopen($path, 'rb');
            if ($handle !== false) {
                while (($line = fgets($handle)) !== false) {
                    $w = trim($line);
                    $wLen = strlen($w);
                    if ($wLen < 2) {
                        continue;
                    }
                    $prefix = $wLen === 2 ? '2:' : substr($w, 0, 3);
                    if (! isset($buckets[$prefix])) {
                        $buckets[$prefix] = "\n{$w}\n";
                    } else {
                        $buckets[$prefix] .= "{$w}\n";
                    }
                }
                fclose($handle);
            }
        }

        self::$prefixBuckets = $buckets;

        return self::$prefixBuckets;
    }

    private static function lexiconPath(): string
    {
        return dirname(__DIR__, 4) . '/resources/data/scowl_en_us_level60.txt';
    }
}
