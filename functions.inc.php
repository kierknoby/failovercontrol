<?php
if (!defined('FREEPBX_IS_AUTH')) {
    die('No direct script access allowed');
}

require_once __DIR__ . '/src/FailoverPolicy.php';
require_once __DIR__ . '/src/Schema.php';
require_once __DIR__ . '/src/Repository.php';

function failovercontrol_destinations(): ?array
{
    try {
        $controls = (new \FreePBX\modules\Failovercontrol\Repository(\FreePBX::Database()))->all();
    } catch (\Throwable $exception) {
        error_log('Failover Control could not register its destinations: ' . $exception->getMessage());
        return null;
    }

    $destinations = [];
    foreach ($controls as $control) {
        $destinations[] = [
            'destination' => 'app-failovercontrol,' . $control['id'] . ',1',
            'description' => '(' . $control['id'] . ') ' . $control['name'],
        ];
    }

    return $destinations ?: null;
}

function failovercontrol_getdest(string $id): array
{
    return ['app-failovercontrol,' . $id . ',1'];
}

function failovercontrol_getdestinfo(string $destination)
{
    if (!preg_match('/^app-failovercontrol,([a-f0-9-]{36}),1$/i', trim($destination), $matches)) {
        return false;
    }

    $control = (new \FreePBX\modules\Failovercontrol\Repository(\FreePBX::Database()))->find($matches[1]);
    if ($control === null) {
        return [];
    }

    return [
        'description' => sprintf(_('Failover Control: %s'), $control['name']),
        'edit_url' => 'config.php?display=failovercontrol&view=form&id=' . urlencode($control['id']),
    ];
}

function failovercontrol_check_destinations($destinations = true): ?array
{
    $controls = (new \FreePBX\modules\Failovercontrol\Repository(\FreePBX::Database()))->all();
    $requested = $destinations === true ? null : (array) $destinations;
    $used = [];

    foreach ($controls as $control) {
        $type = (string) ($control['failover_type'] ?? 'number');
        $destinationId = (string) ($control['failover_destination_id'] ?? '');
        if ($type === 'trunk' && ctype_digit($destinationId) && (int) $destinationId > 0) {
            $destination = 'ext-trunk,' . (int) $destinationId . ',1';
        } elseif ($type === 'misc_destination' && ctype_digit($destinationId) && (int) $destinationId > 0) {
            $destination = 'ext-miscdests,' . (int) $destinationId . ',1';
        } else {
            continue;
        }

        if ($requested !== null && !in_array($destination, $requested, true)) {
            continue;
        }
        $used[] = [
            'dest' => $destination,
            'description' => sprintf(_('Failover Control: %s'), $control['name']),
            'edit_url' => 'config.php?display=failovercontrol&view=form&id=' . urlencode($control['id']),
        ];
    }

    return $used ?: null;
}

function failovercontrol_get_config(string $engine): void
{
    global $ext;
    if ($engine !== 'asterisk') {
        return;
    }

    try {
        $controls = (new \FreePBX\modules\Failovercontrol\Repository(\FreePBX::Database()))->all();
    } catch (\Throwable $exception) {
        error_log('Failover Control could not load its configuration: ' . $exception->getMessage());
        return;
    }

    $context = 'app-failovercontrol';
    foreach ($controls as $control) {
        try {
            failovercontrol_add_control_dialplan($control, $ext, $context);
        } catch (\Throwable $exception) {
            error_log('Failover Control could not resolve control ' . (string) ($control['id'] ?? 'unknown') . ': ' . $exception->getMessage());
            $id = (string) ($control['id'] ?? '');
            if (preg_match('/^[a-f0-9-]{36}$/i', $id) === 1) {
                $ext->add($context, $id, '', new ext_noop('FAILOVERCONTROL:' . $id . ':dependency-error:fallback-suppressed:UID:${UNIQUEID}'));
                $ext->add($context, $id, '', new ext_hangup(3));
            }
        }
    }
}

function failovercontrol_add_control_dialplan(array $control, object $ext, string $context): void
{
    $id = $control['id'];
    $primaryTrunkId = filter_var((string) ($control['primary_trunk_id'] ?? ''), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $trunk = $primaryTrunkId !== false ? \FreePBX::Core()->getTrunkByID($primaryTrunkId) : false;
    $endpoint = is_array($trunk) && strtolower((string) ($trunk['tech'] ?? '')) === 'pjsip'
        ? (string) ($trunk['channelid'] ?? '')
        : '';
    if ($endpoint === '' || !preg_match('/^[A-Za-z0-9_.!:+-]+$/', $endpoint)
        || \FailoverControl\FailoverPolicy::isTrunkDisabled($trunk['disabled'] ?? '')) {
            $ext->add($context, $id, '', new ext_noop('Failover Control: primary PJSIP trunk is not configured'));
            $ext->add($context, $id, '', new ext_hangup(3));
            return;
        }

        $statusExtension = 'fc-status-' . $id;
        $failoverType = (string) ($control['failover_type'] ?? 'number');
        $failoverDestinationId = (string) ($control['failover_destination_id'] ?? '');
        $failoverDestination = null;
        $failoverTarget = null;
        $routeReady = false;
        if ($failoverType === 'number') {
            $routeId = filter_var((string) ($control['outbound_route_id'] ?? ''), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $routeReady = \FailoverControl\FailoverPolicy::outboundRouteEligible(
                $routeId !== false ? $routeId : 0,
                (string) ($control['failover_number'] ?? ''),
                $primaryTrunkId !== false ? $primaryTrunkId : 0,
                \FreePBX::Core()
            ) && !\FailoverControl\FailoverPolicy::matchesLocalInboundDid(
                (string) ($control['failover_number'] ?? ''),
                \FreePBX::Core()
            );
        } elseif ($failoverType === 'trunk' && ctype_digit($failoverDestinationId)
            && filter_var($failoverDestinationId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false) {
            $destinationTrunk = \FreePBX::Core()->getTrunkByID((int) $failoverDestinationId);
            if (is_array($destinationTrunk)
                && strtolower((string) ($destinationTrunk['tech'] ?? '')) !== 'enum'
                && !\FailoverControl\FailoverPolicy::isTrunkDisabled($destinationTrunk['disabled'] ?? '')
                && (int) $failoverDestinationId !== ($primaryTrunkId !== false ? $primaryTrunkId : 0)) {
                $failoverDestination = [
                    'trunkid' => $destinationTrunk['trunkid'] ?? $failoverDestinationId,
                    'tech' => $destinationTrunk['tech'] ?? '',
                    'channelid' => $destinationTrunk['channelid'] ?? '',
                    'disabled' => $destinationTrunk['disabled'] ?? '',
                    'dialoutprefix' => $destinationTrunk['dialoutprefix'] ?? '',
                    'outcid' => $destinationTrunk['outcid'] ?? '',
                    'keepcid' => $destinationTrunk['keepcid'] ?? '',
                    'maxchans' => $destinationTrunk['maxchans'] ?? '',
                    'dialopts' => $destinationTrunk['dialopts'] ?? '',
                ];
                $failoverTarget = ['context' => 'ext-trunk', 'extension' => (int) $failoverDestinationId];
            }
        } elseif ($failoverType === 'misc_destination' && ctype_digit($failoverDestinationId)
            && filter_var($failoverDestinationId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false) {
            $registeredDestinations = \FreePBX::Destinations()->getModuleDestinations('miscdests');
            $destinationString = 'ext-miscdests,' . (int) $failoverDestinationId . ',1';
            $isRegistered = false;
            foreach (is_array($registeredDestinations) ? $registeredDestinations : [] as $registeredDestination) {
                if (!is_array($registeredDestination)) {
                    continue;
                }
                if ((string) ($registeredDestination['destination'] ?? '') === $destinationString) {
                    $isRegistered = true;
                    break;
                }
            }
            $miscDestination = null;
            if ($isRegistered) {
                $miscDestinationResult = \FreePBX::Miscdests()->get((int) $failoverDestinationId);
                $miscDestination = is_array($miscDestinationResult) && isset($miscDestinationResult['id'])
                    ? $miscDestinationResult
                    : ($miscDestinationResult[0] ?? null);
            }
            $miscNumber = is_array($miscDestination)
                ? \FailoverControl\FailoverPolicy::normaliseUkTelephoneNumber((string) ($miscDestination['destdial'] ?? ''))
                : null;
            if (is_array($miscDestination) && (int) ($miscDestination['id'] ?? 0) === (int) $failoverDestinationId
                && trim((string) ($miscDestination['destdial'] ?? '')) !== ''
                && ($miscNumber === null || !\FailoverControl\FailoverPolicy::matchesLocalInboundDid($miscNumber, \FreePBX::Core()))) {
                $failoverDestination = [
                    'id' => $miscDestination['id'],
                    'description' => $miscDestination['description'] ?? '',
                    'destdial' => $miscDestination['destdial'],
                ];
                $failoverTarget = ['context' => 'ext-miscdests', 'extension' => (int) $failoverDestinationId];
            }
        }
        $runtimeConfiguration = \FailoverControl\FailoverPolicy::effectiveRouteMetadata(
            $control,
            \FreePBX::Core(),
            $failoverDestination
        );
        $ext->add($context, $statusExtension, '', new ext_noop('FAILOVERCONTROL:' . $id . ':' . \FailoverControl\FailoverPolicy::fingerprint($control, $runtimeConfiguration)));
        $ext->add($context, $statusExtension, '', new ext_hangup());
        $ext->add($context, $id, '', new ext_gotoif('$["${FC_ACTIVE}" = "1"]', 'loop_blocked'));
        $ext->add($context, $id, '', new ext_setvar('__FC_ACTIVE', '1'));
        $ext->add($context, $id, '', new ext_setvar('FC_DID', '${FILTER(0-9+,${FROM_DID})}'));
        $ext->add($context, $id, '', new ext_gotoif('$[${REGEX("^[+]?[0-9]+$" ${FROM_DID})} != 1]', 'invalid_did'));
        $ext->add($context, $id, '', new ext_gotoif('$["${FC_DID}" != "${FROM_DID}"]', 'invalid_did'));
        $timeout = (int) $control['ring_timeout'];
        if ($timeout > 0) {
            $ext->add($context, $id, '', new ext_setvar('FC_PRIOR_RING_TIMER', '${TRUNK_RING_TIMER}'));
            $ext->add($context, $id, '', new ext_setvar('TRUNK_RING_TIMER', (string) $timeout));
        }
        $ext->add($context, $id, '', new ext_setvar('RINGTIME', ''));
        $ext->add($context, $id, '', new ext_setvar('DIALSTATUS', ''));
        $ext->add($context, $id, '', new ext_setvar('FC_TECH_CAUSE', ''));
        $ext->add($context, $id, '', new ext_setvar('FC_AST_CAUSE', ''));
        $ext->add($context, $id, '', new ext_setvar('FC_PEERS', ''));
        $ext->add($context, $id, '', new ext_setvar('FC_PEER', ''));
        $ext->add($context, $id, '', new extension('HangupCauseClear()'));
        $ext->add($context, $id, '', new ext_noop('FAILOVERCONTROL:' . $id . ':primary-attempt:UID:${UNIQUEID}'));
        $ext->add($context, $id, '', new ext_macro('dialout-trunk', (int) $control['primary_trunk_id'] . ',${FC_DID},,on'));
        if ($timeout > 0) {
            $ext->add($context, $id, '', new ext_setvar('TRUNK_RING_TIMER', '${FC_PRIOR_RING_TIMER}'));
        }
        $ext->add($context, $id, '', new ext_gotoif('$["${DIALSTATUS}" = "ANSWER"]', 'done'));

        $failoverGenerated = (int) $control['enabled'] === 1
            && ($failoverType === 'number' ? \FailoverControl\FailoverPolicy::normaliseUkTelephoneNumber((string) ($control['failover_number'] ?? '')) !== null && $routeReady : $failoverTarget !== null)
            && \FailoverControl\FailoverPolicy::hasFailureCondition($control);
        if ($failoverGenerated) {
            foreach (\FailoverControl\FailoverPolicy::selectedFailureConditions($control) as $condition) {
                if ($condition === 'unavailable') {
                    $ext->add($context, $id, '', new ext_gotoif('$["${DIALSTATUS}" = "CHANUNAVAIL"]', 'test_unavailable'));
                    $ext->add($context, $id, '', new ext_gotoif('$["${DIALSTATUS}" = "CONGESTION"]', 'test_unavailable'));
                    $ext->add($context, $id, '', new ext_gotoif('$["${DIALSTATUS}" = "NOANSWER"]', 'test_unavailable'));
                } elseif ($condition === 'busy') {
                    $ext->add($context, $id, '', new ext_gotoif('$["${DIALSTATUS}" = "BUSY"]', 'test_busy'));
                } elseif ($condition === 'no_answer') {
                    if (!in_array('unavailable', \FailoverControl\FailoverPolicy::selectedFailureConditions($control), true)) {
                        $ext->add($context, $id, '', new ext_gotoif('$["${DIALSTATUS}" = "NOANSWER"]', 'test_no_answer'));
                    }
                }
            }
            $ext->add($context, $id, '', new ext_goto('primary_result'));
            if (in_array('busy', \FailoverControl\FailoverPolicy::selectedFailureConditions($control), true)) {
                $ext->add($context, $id, 'test_busy', new ext_setvar('FC_PEERS', '${HANGUPCAUSE_KEYS()}'));
                $ext->add($context, $id, '', new ext_gotoif('$["${FC_PEERS}" = ""]', 'failover'));
                $ext->add($context, $id, '', new ext_gotoif('${REGEX("^[^,]+$" ${FC_PEERS})}', 'read_busy_tech_cause', 'primary_result'));
                $ext->add($context, $id, 'read_busy_tech_cause', new ext_setvar('FC_TECH_CAUSE', '${TOUPPER(${HANGUPCAUSE(${FC_PEERS},tech)})}'));
                $ext->add($context, $id, '', new ext_gotoif('${REGEX("SIP (401|403|603)" ${FC_TECH_CAUSE})}', 'primary_result', 'failover'));
            }
            if (in_array('no_answer', \FailoverControl\FailoverPolicy::selectedFailureConditions($control), true)
                && !in_array('unavailable', \FailoverControl\FailoverPolicy::selectedFailureConditions($control), true)) {
                $ext->add($context, $id, 'test_no_answer', new ext_setvar('FC_PEERS', '${HANGUPCAUSE_KEYS()}'));
                $ext->add($context, $id, '', new ext_gotoif('$["${FC_PEERS}" = ""]', 'failover'));
                $ext->add($context, $id, '', new ext_gotoif('${REGEX("^[^,]+$" ${FC_PEERS})}', 'read_no_answer_tech_cause', 'primary_result'));
                $ext->add($context, $id, 'read_no_answer_tech_cause', new ext_setvar('FC_TECH_CAUSE', '${TOUPPER(${HANGUPCAUSE(${FC_PEERS},tech)})}'));
                $ext->add($context, $id, '', new ext_gotoif('${REGEX("SIP (401|403|603)" ${FC_TECH_CAUSE})}', 'primary_result', 'failover'));
            }
            if (in_array('unavailable', \FailoverControl\FailoverPolicy::selectedFailureConditions($control), true)) {
                $ext->add($context, $id, 'test_unavailable', new ext_setvar('FC_PEERS', '${HANGUPCAUSE_KEYS()}'));
                $ext->add($context, $id, '', new ext_gotoif('$["${FC_PEERS}" = ""]', 'cause_only'));
                $ext->add($context, $id, '', new ext_gotoif('${REGEX("^[^,]+$" ${FC_PEERS})}', 'read_tech_cause', 'primary_result'));
                $ext->add($context, $id, 'read_tech_cause', new ext_setvar('FC_TECH_CAUSE', '${TOUPPER(${HANGUPCAUSE(${FC_PEERS},tech)})}'));
                $ext->add($context, $id, '', new ext_gotoif('${REGEX("SIP (401|403|603)" ${FC_TECH_CAUSE})}', 'explicit_rejection'));
                $ext->add($context, $id, '', new ext_gotoif('${REGEX("SIP 408" ${FC_TECH_CAUSE})}', 'test_timeout', 'check_503'));
                $ext->add($context, $id, 'check_503', new ext_gotoif('${REGEX("SIP (503|504)" ${FC_TECH_CAUSE})}', 'failover', 'check_unknown_sip'));
                $ext->add($context, $id, 'check_unknown_sip', new ext_gotoif('${REGEX("SIP [0-9][0-9][0-9]" ${FC_TECH_CAUSE})}', 'unknown_sip_response', 'cause_only'));
                $ext->add($context, $id, 'explicit_rejection', new ext_goto('primary_result'));
                $ext->add($context, $id, 'unknown_sip_response', new ext_gotoif('$["${DIALSTATUS}" = "BUSY"]', in_array('busy', \FailoverControl\FailoverPolicy::selectedFailureConditions($control), true) ? 'failover' : 'check_unknown_noanswer'));
                $ext->add($context, $id, 'check_unknown_noanswer', new ext_gotoif('$["${DIALSTATUS}" = "NOANSWER"]', in_array('no_answer', \FailoverControl\FailoverPolicy::selectedFailureConditions($control), true) ? 'failover' : 'primary_result', 'primary_result'));
                $ext->add($context, $id, 'cause_only', new ext_goto('numeric_cause_check'));
                $ext->add($context, $id, 'numeric_cause_check', new ext_setvar('FC_AST_CAUSE', '${HANGUPCAUSE}'));
                $ext->add($context, $id, '', new ext_gotoif('$["${DIALSTATUS}" = "NOANSWER" & "${FC_AST_CAUSE}" = "18" & "${RINGTIME}" = ""]', 'failover'));
                $ext->add($context, $id, '', new ext_gotoif('$["${DIALSTATUS}" = "CHANUNAVAIL" & "${FC_AST_CAUSE}" = "20"]', 'failover'));
                $ext->add($context, $id, '', new ext_gotoif('$["${DIALSTATUS}" = "CHANUNAVAIL" & ("${FC_AST_CAUSE}" = "38" | "${FC_AST_CAUSE}" = "41")]','failover'));
                $ext->add($context, $id, '', new ext_gotoif('$["${DIALSTATUS}" = "CONGESTION" & ("${FC_AST_CAUSE}" = "38" | "${FC_AST_CAUSE}" = "41" | "${FC_AST_CAUSE}" = "42" | "${FC_AST_CAUSE}" = "102")]','failover'));
                if (in_array('no_answer', \FailoverControl\FailoverPolicy::selectedFailureConditions($control), true)) {
                    $ext->add($context, $id, '', new ext_gotoif('$["${DIALSTATUS}" = "NOANSWER"]', 'failover'));
                }
                $ext->add($context, $id, '', new ext_goto('primary_result'));
                $noAnswerTarget = in_array('no_answer', \FailoverControl\FailoverPolicy::selectedFailureConditions($control), true)
                    ? 'failover'
                    : 'primary_result';
                $ext->add($context, $id, 'test_timeout', new ext_gotoif('$["${RINGTIME}" = ""]', 'failover', 'test_timeout_after_ringing'));
                $ext->add($context, $id, 'test_timeout_after_ringing', new ext_gotoif('$["${DIALSTATUS}" = "NOANSWER"]', $noAnswerTarget, 'primary_result'));
            }
            $ext->add($context, $id, 'failover', new ext_noop('FAILOVERCONTROL:' . $id . ':failover-attempt:DID:${FC_DID}:STATUS:${DIALSTATUS}:CAUSE:${FC_TECH_CAUSE}:UID:${UNIQUEID}'));
            if ($failoverType === 'number') {
                $number = \FailoverControl\FailoverPolicy::normaliseUkTelephoneNumber((string) $control['failover_number']);
                $routeId = filter_var((string) $control['outbound_route_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $ext->add($context, $id, '', new ext_dial('Local/' . $number . '@outrt-' . (int) $routeId . '/n', ',g'));
                $ext->add($context, $id, '', new ext_gotoif('$["${DIALSTATUS}" = "ANSWER"]', 'done'));
                $ext->add($context, $id, '', new ext_noop('FAILOVERCONTROL:' . $id . ':fallback-result:DID:${FC_DID}:STATUS:${DIALSTATUS}:UID:${UNIQUEID}'));
                $ext->add($context, $id, '', new ext_goto('generic_failure'));
            } else {
                $ext->add($context, $id, '', new ext_goto('1', (string) $failoverTarget['extension'], (string) $failoverTarget['context']));
            }
        } else {
            $ext->add($context, $id, '', new ext_goto('primary_result'));
        }

        $ext->add($context, $id, 'invalid_did', new ext_hangup(21));
        $ext->add($context, $id, 'done', new ext_hangup());
        $ext->add($context, $id, 'loop_blocked', new ext_noop('FAILOVERCONTROL:' . $id . ':recursive-call-blocked:UID:${UNIQUEID}'));
        $ext->add($context, $id, '', new ext_hangup(21));
        $ext->add($context, $id, 'primary_result', new ext_gotoif('$["${DIALSTATUS}" = "BUSY"]', 'macro-dialout-trunk,s-BUSY,1', 'check_noanswer'));
        $ext->add($context, $id, 'check_noanswer', new ext_gotoif('$["${DIALSTATUS}" = "NOANSWER"]', 'macro-dialout-trunk,s-NOANSWER,1', 'generic_failure'));
        $ext->add($context, $id, 'generic_failure', new extension('Progress()'));
        $ext->add($context, $id, '', new ext_macro('outisbusy'));
        $ext->add($context, $id, '', new extension('Congestion(20)'));
        $ext->add($context, $id, '', new ext_hangup());
}