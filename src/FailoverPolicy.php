<?php
declare(strict_types=1);

namespace FailoverControl;

final class FailoverPolicy
{
    public const MODULE_VERSION = '0.3.0';

    public static function normaliseUkTelephoneNumber(string $number): ?string
    {
        $number = preg_replace('/[\s().-]/', '', trim($number));
        if (!is_string($number) || !preg_match('/^\+?\d+$/', $number)) {
            return null;
        }

        if (str_starts_with($number, '+44')) {
            $national = substr($number, 3);
        } elseif (str_starts_with($number, '0044')) {
            $national = substr($number, 4);
        } elseif (str_starts_with($number, '44')) {
            $national = substr($number, 2);
        } elseif (str_starts_with($number, '0')) {
            $national = substr($number, 1);
        } else {
            return null;
        }

        if (!preg_match('/^(?:1\d{8,9}|2\d{9}|7[1-57-9]\d{8})$/', $national)) {
            return null;
        }

        return '0' . $national;
    }

    public static function shouldFailover(string $dialStatus, ?string $technologyCause, array $settings, ?int $hangupCause = null, bool $ringObserved = false): bool
    {
        if (empty($settings['enabled'])) {
            return false;
        }

        $dialStatus = strtoupper($dialStatus);
        $conditions = self::selectedFailureConditions($settings);
        if (is_string($technologyCause)) {
            $technologyCause = strtoupper($technologyCause);
        }
        $hasTechnologyResponse = is_string($technologyCause)
            && preg_match('/\bSIP \d{3}\b/', $technologyCause) === 1;

        // Explicit rejection must not be reclassified by conflicting numeric causes.
        if (is_string($technologyCause)
            && preg_match('/\bSIP (?:401|403|603)\b/', $technologyCause) === 1) {
            return false;
        }

        if (in_array('unavailable', $conditions, true)) {
            if (in_array($dialStatus, ['CHANUNAVAIL', 'CONGESTION', 'NOANSWER'], true) && is_string($technologyCause)) {
                if (preg_match('/\bSIP 408\b/', $technologyCause) === 1) {
                    return !$ringObserved || (in_array('no_answer', $conditions, true) && $dialStatus === 'NOANSWER');
                }
                if (preg_match('/\bSIP 480\b/', $technologyCause) === 1) {
                    return in_array('no_answer', $conditions, true) && $dialStatus === 'NOANSWER';
                }
                if (preg_match('/\bSIP (503|504)\b/', $technologyCause) === 1) {
                    return true;
                }
            }
            if (!$hasTechnologyResponse && $dialStatus === 'NOANSWER' && $hangupCause === 18 && !$ringObserved) {
                return true;
            }
            if (!$hasTechnologyResponse && $dialStatus === 'CHANUNAVAIL' && in_array($hangupCause, [20, 38, 41], true)) {
                return true;
            }
            if (!$hasTechnologyResponse && $dialStatus === 'CONGESTION' && in_array($hangupCause, [38, 41, 42, 102], true)) {
                return true;
            }
        }

        if (in_array('busy', $conditions, true) && $dialStatus === 'BUSY') {
            return true;
        }

        return in_array('no_answer', $conditions, true) && $dialStatus === 'NOANSWER';
    }

    public static function fingerprint(array $control, array $runtimeConfiguration = []): string
    {
        $fields = [
            'id', 'name', 'description', 'primary_trunk_id', 'outbound_route_id',
            'failover_type', 'failover_destination_id', 'failover_number', 'enabled', 'on_unavailable', 'on_busy',
            'on_no_answer', 'ring_timeout',
        ];
        $configuration = [];
        foreach ($fields as $field) {
            $configuration[$field] = (string) ($control[$field] ?? '');
        }
        $configuration['failover_number'] = self::normaliseUkTelephoneNumber((string) ($control['failover_number'] ?? '')) ?? '';

        return hash('sha256', json_encode([
            'module_version' => self::MODULE_VERSION,
            'control' => $configuration,
            'runtime' => self::canonicalise($runtimeConfiguration),
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '');
    }

    public static function effectiveRouteMetadata(array $control, object $core, ?array $failoverDestination = null): array
    {
        $primaryTrunkId = filter_var((string) ($control['primary_trunk_id'] ?? ''), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $primary = $primaryTrunkId !== false ? $core->getTrunkByID($primaryTrunkId) : false;
        $primaryDialRules = $primaryTrunkId !== false ? $core->getTrunkDialRulesByID($primaryTrunkId) : [];
        $failoverType = (string) ($control['failover_type'] ?? 'number');
        $routeValue = $failoverType === 'number' ? filter_var((string) ($control['outbound_route_id'] ?? ''), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        $routeId = $routeValue !== false ? $routeValue : 0;
        $route = null;
        foreach ($core->getAllRoutes() as $candidate) {
            if ((int) ($candidate['route_id'] ?? 0) === $routeId) {
                $route = $candidate;
                break;
            }
        }

        $patterns = $route !== null ? $core->getRoutePatternsByID($routeId) : [];
        $trunkIds = $route !== null ? $core->getRouteTrunksByID($routeId) : [];
        $trunks = [];
        foreach (is_array($trunkIds) ? $trunkIds : [] as $trunkId) {
            $trunk = $core->getTrunkByID((int) $trunkId);
            if (is_array($trunk)) {
                $trunks[] = [
                    'trunkid' => $trunk['trunkid'] ?? $trunkId,
                    'tech' => $trunk['tech'] ?? '',
                    'channelid' => $trunk['channelid'] ?? '',
                    'disabled' => $trunk['disabled'] ?? '',
                    'dialoutprefix' => $trunk['dialoutprefix'] ?? '',
                    'maxchans' => $trunk['maxchans'] ?? '',
                    'continue' => $trunk['continue'] ?? '',
                    'dial_rules' => $core->getTrunkDialRulesByID((int) $trunkId),
                ];
            }
        }

        return [
            'primary' => is_array($primary) ? [
                'trunkid' => $primary['trunkid'] ?? '',
                'tech' => $primary['tech'] ?? '',
                'channelid' => $primary['channelid'] ?? '',
                'disabled' => $primary['disabled'] ?? '',
                'dialoutprefix' => $primary['dialoutprefix'] ?? '',
                'outcid' => $primary['outcid'] ?? '',
                'keepcid' => $primary['keepcid'] ?? '',
                'maxchans' => $primary['maxchans'] ?? '',
                'dialopts' => $primary['dialopts'] ?? '',
            ] : null,
            'primary_dial_rules' => is_array($primaryDialRules) ? $primaryDialRules : [],
            'route' => $route,
            'route_dial_rules' => is_array($route['dialrules'] ?? null) ? $route['dialrules'] : ($route['route_dial_rules'] ?? []),
            'patterns' => is_array($patterns) ? $patterns : [],
            'trunks' => $trunks,
            'local_dids' => self::canonicalise($core->getAllDIDs()),
            'failover_destination' => self::canonicalise($failoverDestination),
        ];
    }

    private static function canonicalise($value)
    {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::canonicalise($item);
        }
        return $value;
    }

    public static function matchesAsteriskPattern(string $number, string $pattern): bool
    {
        if ($number === '' || preg_match('/^\+?\d+$/', $number) !== 1) {
            return false;
        }

        if ($pattern === '') {
            return false;
        }
        if ($pattern[0] === '_') {
            $pattern = substr($pattern, 1);
        } elseif (preg_match('/[XZN\[\].!]/', $pattern) !== 1) {
            return preg_match('/^\+?\d+$/', $pattern) === 1 && $number === $pattern;
        }
        $regex = '';
        $waitsForMore = false;
        $length = strlen($pattern);
        for ($index = 0; $index < $length; $index++) {
            $character = $pattern[$index];
            if ($character === 'X') {
                $regex .= '[0-9]';
            } elseif ($character === 'Z') {
                $regex .= '[1-9]';
            } elseif ($character === 'N') {
                $regex .= '[2-9]';
            } elseif ($character === '.') {
                if ($index !== $length - 1) {
                    return false;
                }
                $regex .= '[0-9]+';
            } elseif ($character === '!') {
                if ($index !== $length - 1) {
                    return false;
                }
                $regex .= '[0-9]*';
                $waitsForMore = true;
            } elseif ($character === '[') {
                $close = strpos($pattern, ']', $index + 1);
                if ($close === false) {
                    return false;
                }
                $range = substr($pattern, $index + 1, $close - $index - 1);
                if ($range === '' || preg_match('/^[0-9-]+$/', $range) !== 1) {
                    return false;
                }
                $regex .= '[' . $range . ']';
                $index = $close;
            } elseif (ctype_digit($character)) {
                $regex .= $character;
            } else {
                return false;
            }
        }

        return preg_match('/^' . $regex . '$/', $number) === 1 && !$waitsForMore;
    }

    public static function routePreservesUkDestination(int $routeId, string $number, object $core): bool
    {
        $canonicalNumber = self::normaliseUkTelephoneNumber($number);
        if ($canonicalNumber === null) {
            return false;
        }

        $matchesRoute = false;
        foreach ($core->getRoutePatternsByID($routeId) as $pattern) {
            if (!empty($pattern['match_cid'])) {
                continue;
            }
            $dialPattern = (string) ($pattern['match_pattern_prefix'] ?? '') . (string) ($pattern['match_pattern_pass'] ?? '');
            if (self::matchesAsteriskPattern($canonicalNumber, $dialPattern)) {
                $matchesRoute = true;
                break;
            }
        }
        if (!$matchesRoute) {
            return false;
        }

        $trunkIds = $core->getRouteTrunksByID($routeId);
        foreach (is_array($trunkIds) ? $trunkIds : [] as $trunkId) {
            $trunk = $core->getTrunkByID((int) $trunkId);
            if (!is_array($trunk) || self::isTrunkDisabled($trunk['disabled'] ?? '')) {
                continue;
            }
            // Core owns the actual rewrite; this only establishes route eligibility.
            return true;
        }

        return false;
    }

    public static function outboundRouteEligible(int $routeId, string $number, int $primaryTrunkId, object $core): bool
    {
        $canonicalNumber = self::normaliseUkTelephoneNumber($number);
        if ($routeId < 1 || $primaryTrunkId < 1 || $canonicalNumber === null) {
            return false;
        }

        $route = null;
        foreach ($core->getAllRoutes() as $candidate) {
            if ((int) ($candidate['route_id'] ?? 0) === $routeId) {
                $route = $candidate;
                break;
            }
        }
        if (!is_array($route)
            || trim((string) ($route['password'] ?? '')) !== ''
            || !empty($route['time_group_id'])
            || !empty($route['emergency_route'])
            || trim((string) ($route['dest'] ?? '')) !== '') {
            return false;
        }

        $matchesNumber = false;
        foreach ($core->getRoutePatternsByID($routeId) as $pattern) {
            if (!empty($pattern['match_cid'])) {
                continue;
            }
            $dialPattern = (string) ($pattern['match_pattern_prefix'] ?? '') . (string) ($pattern['match_pattern_pass'] ?? '');
            if (self::matchesAsteriskPattern($canonicalNumber, $dialPattern)) {
                $matchesNumber = true;
                break;
            }
        }
        if (!$matchesNumber) {
            return false;
        }

        $trunkIds = $core->getRouteTrunksByID($routeId);
        if (!is_array($trunkIds) || !$trunkIds) {
            return false;
        }
        foreach ($trunkIds as $trunkId) {
            if ((int) $trunkId === $primaryTrunkId) {
                return false;
            }
        }

        if (!self::routePreservesUkDestination($routeId, $canonicalNumber, $core)) {
            return false;
        }
        foreach ($trunkIds as $trunkId) {
            $trunk = $core->getTrunkByID((int) $trunkId);
            if (is_array($trunk) && !self::isTrunkDisabled($trunk['disabled'] ?? '')) {
                return true;
            }
        }

        return false;
    }

    public static function matchesLocalInboundDid(string $number, object $core): bool
    {
        $dids = $core->getAllDIDs();
        if (!is_array($dids)) {
            return true;
        }
        foreach ($dids as $did) {
            if (!is_array($did)) {
                return true;
            }
            $pattern = (string) ($did['extension'] ?? '');
            if ($pattern !== '' && (self::normaliseUkTelephoneNumber($pattern) === $number
                || self::matchesAsteriskPattern($number, $pattern))) {
                return true;
            }
        }
        return false;
    }

    public static function isTrunkDisabled($value): bool
    {
        return in_array(strtolower(trim((string) $value)), ['1', 'on', 'yes', 'true'], true);
    }

    public static function hasFailureCondition(array $control): bool
    {
        return self::selectedFailureConditions($control) !== [];
    }

    public static function selectedFailureConditions(array $control): array
    {
        $conditions = [];
        if (!empty($control['on_unavailable'])) {
            $conditions[] = 'unavailable';
        }
        if (!empty($control['on_busy'])) {
            $conditions[] = 'busy';
        }
        if (!empty($control['on_no_answer'])) {
            $conditions[] = 'no_answer';
        }
        return $conditions;
    }
}