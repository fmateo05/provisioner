<?php
ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);


function _get_account_db($account_id) {
        // account/xx/xx/xxxxxxxxxxxxxxxx
        return "account/" . substr_replace(substr_replace($account_id, "/", 2, 0), "/", 5, 0);
    }
function device_value_user($device_key_value,$account_db,$conn){


$result_user['presence_id'] = $request_data_device['presence_id'] ?: '100' ;


//file_put_contents('/var/www/html/webhook-data.log',print_r($command_user,true));

return $result_user['presence_id'];

//file_put_contents("/var/www/html/webhook-data.log",print_r($json,true), FILE_APPEND);
}

function clamp_float(float $val, float $min, float $max): float {
    return max($min, min($max, $val));
}

/**
 * Convierte un porcentaje a un valor dentro del rango [min, max] del dispositivo.
 * - $mode = 'signed': -100 => min, 0 => default (o punto medio), +100 => max
 * - $mode = 'unsigned': 0 => min, 100 => max
 */
function percent_to_device_volume(
    float $percent,
    array $profile,
    string $mode = 'signed',
    float $step = 1.0
) {
    $min     = (float)$profile['min'];
    $max     = (float)$profile['max'];
    $default = isset($profile['default']) ? (float)$profile['default'] : (($min + $max) / 2.0);

    if ($mode === 'unsigned') {
        $p = clamp_float($percent, 0.0, 100.0) / 100.0;
        $raw = $min + ($p * ($max - $min));
    } else {
        $p = clamp_float($percent, -100.0, 100.0);
        if ($p < 0) {
            $ratio = ($p + 100.0) / 100.0; // -100 -> 0, 0 -> 1
            $raw = $min + ($ratio * ($default - $min));
        } elseif ($p > 0) {
            $ratio = $p / 100.0; // 0 -> 0, +100 -> 1
            $raw = $default + ($ratio * ($max - $default));
        } else {
            $raw = $default;
        }
    }

    $stepped = round($raw / $step) * $step;
    $clamped = clamp_float($stepped, min($min, $max), max($min, $max));

    return (floor($step) == $step) ? (int)round($clamped) : round($clamped, 2);
}



function build_yealink_t2x_volume_vars(array $device_doc, array $profile): array {
    $audio = $device_doc['settings']['audio'] ?? [];
    $mode  = (($audio['scale'] ?? 'signed') === 'unsigned') ? 'unsigned' : 'signed';

    $speaker_pct = (float)($audio['speaker_pct'] ?? 0);
    $handset_pct = (float)($audio['handset_pct'] ?? 0);
    $headset_pct = (float)($audio['headset_pct'] ?? $speaker_pct);

    $tone_speaker_pct = (float)($audio['tone_speaker_pct'] ?? $speaker_pct);
    $tone_handset_pct = (float)($audio['tone_handset_pct'] ?? $handset_pct);
    $tone_headset_pct = (float)($audio['tone_headset_pct'] ?? $headset_pct);

    return [
        'voice.handfree.spk_vol' => (string)percent_to_device_volume($speaker_pct,      $profile['spk_vol']['speaker'], $mode, 1),
        'voice.handset.spk_vol'  => (string)percent_to_device_volume($handset_pct,      $profile['spk_vol']['handset'], $mode, 1),
        'voice.headset.spk_vol'  => (string)percent_to_device_volume($headset_pct,      $profile['spk_vol']['headset'], $mode, 1),
        'voice.handfree.tone_vol'=> (string)percent_to_device_volume($tone_speaker_pct, $profile['tone_vol']['speaker'], $mode, 1),
        'voice.handset.tone_vol' => (string)percent_to_device_volume($tone_handset_pct, $profile['tone_vol']['handset'], $mode, 1),
        'voice.headset.tone_vol' => (string)percent_to_device_volume($tone_headset_pct, $profile['tone_vol']['headset'], $mode, 1),
    ];
}

function build_grandstream_volume_vars(
    array $device_doc,
    array $profiles,
    string $family = 'default'
): array {
    $audio   = $device_doc['settings']['audio'] ?? [];
    $key     = strtolower(trim($family));
    $profile = $profiles[$key] ?? $profiles['default'];
    $mode    = (($audio['scale'] ?? $profile['scale_mode']) === 'unsigned') ? 'unsigned' : 'signed';

    $speaker_pct = (float)($audio['speaker_pct'] ?? 0);
    $handset_pct = (float)($audio['handset_pct'] ?? 0);
    $headset_pct = (float)($audio['headset_pct'] ?? $speaker_pct);
    $ringer_pct  = (float)($audio['ringer_pct']  ?? $speaker_pct);

    return [
        'grandstream_speaker_vol' => (string)percent_to_device_volume($speaker_pct, $profile['speaker'], $mode, 1.0),
        'grandstream_handset_vol' => (string)percent_to_device_volume($handset_pct, $profile['handset'], $mode, 1.0),
        'grandstream_headset_vol' => (string)percent_to_device_volume($headset_pct, $profile['headset'], $mode, 1.0),
        'grandstream_ringer_vol'  => (string)percent_to_device_volume($ringer_pct,  $profile['ringer'],  $mode, 1.0),
    ];
}


function build_polycom_volume_vars(
    array $device_doc,
    array $profiles,
    string $family = 'default'
): array {
    $audio   = $device_doc['settings']['audio'] ?? [];
    $profile = $profiles[strtolower($family)] ?? $profiles['default'];
    $mode    = (($audio['scale'] ?? $profile['scale_mode']) === 'unsigned') ? 'unsigned' : 'signed';

    $speaker_pct = (float)($audio['speaker_pct'] ?? 0);
    $handset_pct = (float)($audio['handset_pct'] ?? 0);
    $headset_pct = (float)($audio['headset_pct'] ?? $speaker_pct);

    return [
        'polycom_speaker_vol' => (string)percent_to_device_volume($speaker_pct, $profile['speaker'], $mode, 1),
        'polycom_handset_vol' => (string)percent_to_device_volume($handset_pct, $profile['handset'], $mode, 1),
        'polycom_headset_vol' => (string)percent_to_device_volume($headset_pct, $profile['headset'], $mode, 1),
    ];
}

function upsert_device_setting_value(
    $conn_pg,
    string $device_uuid,
    string $domain_uuid,
    string $category,
    string $subcategory,
    string $name,
    string $value,
    bool $enabled = true,
    string $description = '',
    ?string $actor_user_uuid = null
): bool {
    if (!$conn_pg) {
        return false;
    }

    if (!@pg_query($conn_pg, 'BEGIN')) {
        return false;
    }

    $enabled_pg = $enabled ? 't' : 'f';

    $sel_sql = "SELECT device_setting_uuid
                FROM public.v_device_settings
                WHERE device_uuid = $1
                  AND device_setting_category = $2
                  AND device_setting_subcategory = $3
                ORDER BY insert_date ASC NULLS LAST, device_setting_uuid ASC
                LIMIT 1
                FOR UPDATE;";

    $sel_res = @pg_query_params($conn_pg, $sel_sql, [
        $device_uuid,
        $category,
        $subcategory,
    ]);

    if (!$sel_res) {
        @pg_query($conn_pg, 'ROLLBACK');
        return false;
    }

    $row = pg_fetch_assoc($sel_res);

    if ($row && !empty($row['device_setting_uuid'])) {
        $upd_sql = "UPDATE public.v_device_settings
                    SET domain_uuid                = $1,
                        device_setting_name        = $2,
                        device_setting_value       = $3,
                        device_setting_enabled     = $4,
                        device_setting_description = $5,
                        update_date                = NOW(),
                        update_user                = COALESCE($6::uuid, update_user)
                    WHERE device_setting_uuid = $7::uuid;";

        $ok = (bool)@pg_query_params($conn_pg, $upd_sql, [
            $domain_uuid,
            $name,
            $value,
            $enabled_pg,
            $description,
            $actor_user_uuid,
            $row['device_setting_uuid'],
        ]);
    } else {
        $ins_sql = "INSERT INTO public.v_device_settings (
                        device_setting_uuid,
                        device_uuid,
                        domain_uuid,
                        device_setting_category,
                        device_setting_subcategory,
                        device_setting_name,
                        device_setting_value,
                        device_setting_enabled,
                        device_setting_description,
                        insert_date,
                        insert_user,
                        update_date,
                        update_user
                    ) VALUES (
                        gen_random_uuid(),
                        $1::uuid,
                        $2::uuid,
                        $3,
                        $4,
                        $5,
                        $6,
                        $7,
                        $8,
                        NOW(),
                        $9::uuid,
                        NOW(),
                        $9::uuid
                    );";

        $ok = (bool)@pg_query_params($conn_pg, $ins_sql, [
            $device_uuid,
            $domain_uuid,
            $category,
            $subcategory,
            $name,
            $value,
            $enabled_pg,
            $description,
            $actor_user_uuid,
        ]);
    }

    if (!$ok) {
        @pg_query($conn_pg, 'ROLLBACK');
        return false;
    }

    return (bool)@pg_query($conn_pg, 'COMMIT');
}


function sync_device_volumes_to_fusionpbx(
    $conn_pg,
    string $device_uuid,
    string $domain_uuid,
    string $vendor,
    array $resolved_vars,
    ?string $actor_user_uuid = null
): void {
    $vendor = strtolower(trim($vendor));

    foreach ($resolved_vars as $subcat => $val) {
        upsert_device_setting_value(
            $conn_pg,
            $device_uuid,
            $domain_uuid,
            'provision',
            $subcat,
            'text',
            (string)$val,
            true,
            "Auto-synced {$vendor} volume from device.settings.audio",
            $actor_user_uuid
        );
    }
}



function resolve_polycom_tz_from_db($conn_pg, ?string $account_tz, array $fallback_map): array {
    $key = strtolower(str_replace('-', '_', trim((string)$account_tz)));
    if ($key === '') {
        $key = 'auto';
    }

    if ($conn_pg) {
        $sql = "SELECT gmt_offset, dst_enable
                FROM public.provision_polycom_timezones
                WHERE iana_key = $1 AND is_active = TRUE
                LIMIT 1;";
        $res = @pg_query_params($conn_pg, $sql, [$key]);
        if ($res && pg_num_rows($res) > 0) {
            return pg_fetch_assoc($res);
        }
    }

    return $fallback_map[$key] ?? $fallback_map['auto'];
}

function resolve_polycom_language_from_db($conn_pg, array $account_doc, array $fallback_map): array {
    $candidates = [
        $account_doc['language'] ?? null,
        $account_doc['ui_language'] ?? null,
        $account_doc['prefs']['language'] ?? null,
    ];

    $key = 'auto';
    foreach ($candidates as $candidate) {
        if (is_string($candidate) && trim($candidate) !== '') {
            $key = strtolower(str_replace('_', '-', trim($candidate)));
            break;
        }
    }

    if ($conn_pg) {
        $sql = "SELECT display_language, lang_code, fusion_tag
                FROM public.provision_polycom_languages
                WHERE lang_key = $1 AND is_active = TRUE
                LIMIT 1;";
        $res = @pg_query_params($conn_pg, $sql, [$key]);
        if ($res && pg_num_rows($res) > 0) {
            return pg_fetch_assoc($res);
        }
    }

    return $fallback_map[$key] ?? $fallback_map['auto'];
}

function seed_polycom_timezones($conn_pg, array $map): void {
    $sql = "INSERT INTO public.provision_polycom_timezones (
                iana_key, label, gmt_offset, dst_enable
            ) VALUES ($1, $2, $3, $4)
            ON CONFLICT (iana_key) DO UPDATE
            SET label      = EXCLUDED.label,
                gmt_offset = EXCLUDED.gmt_offset,
                dst_enable = EXCLUDED.dst_enable,
                updated_at = NOW();";

    foreach ($map as $iana_key => $row) {
        pg_query_params($conn_pg, $sql, [
            strtolower(str_replace('-', '_', trim($iana_key))),
            $row['label'],
            $row['gmt_offset'],
            $row['dst_enable'],
        ]);
    }
}

function seed_polycom_languages($conn_pg, array $map): void {
    $sql = "INSERT INTO public.provision_polycom_languages (
                lang_key, label, display_language, lang_code, fusion_tag
            ) VALUES ($1, $2, $3, $4, $5)
            ON CONFLICT (lang_key) DO UPDATE
            SET label            = EXCLUDED.label,
                display_language = EXCLUDED.display_language,
                lang_code        = EXCLUDED.lang_code,
                fusion_tag       = EXCLUDED.fusion_tag,
                updated_at       = NOW();";

    foreach ($map as $lang_key => $row) {
        pg_query_params($conn_pg, $sql, [
            strtolower(str_replace('_', '-', trim($lang_key))),
            $row['label'],
            $row['display_language'],
            $row['lang_code'],
            $row['fusion_tag'],
        ]);
    }
}

function resolve_fanvil_tz_from_db($conn_pg, ?string $account_tz, array $fallback_map): array {
    $key = strtolower(str_replace('-', '_', trim((string)$account_tz)));
    if ($key === '') {
        $key = 'auto';
    }

    if ($conn_pg) {
        $sql = "SELECT fv_tz, gmt_offset, dst_enable
                FROM public.provision_fanvil_timezones
                WHERE iana_key = $1 AND is_active = TRUE
                LIMIT 1;";
        $res = @pg_query_params($conn_pg, $sql, [$key]);
        if ($res && pg_num_rows($res) > 0) {
            return pg_fetch_assoc($res);
        }
    }

    return $fallback_map[$key] ?? $fallback_map['auto'];
}

function resolve_fanvil_language_from_db($conn_pg, array $account_doc, array $fallback_map): array {
    $candidates = [
        $account_doc['language'] ?? null,
        $account_doc['ui_language'] ?? null,
        $account_doc['prefs']['language'] ?? null,
    ];

    $key = 'auto';
    foreach ($candidates as $candidate) {
        if (is_string($candidate) && trim($candidate) !== '') {
            $key = strtolower(str_replace('_', '-', trim($candidate)));
            break;
        }
    }

    if ($conn_pg) {
        $sql = "SELECT fv_lang, lang_code, fusion_tag
                FROM public.provision_fanvil_languages
                WHERE lang_key = $1 AND is_active = TRUE
                LIMIT 1;";
        $res = @pg_query_params($conn_pg, $sql, [$key]);
        if ($res && pg_num_rows($res) > 0) {
            return pg_fetch_assoc($res);
        }
    }

    return $fallback_map[$key] ?? $fallback_map['auto'];
}

function seed_fanvil_timezones($conn_pg, array $map): void {
    $sql = "INSERT INTO public.provision_fanvil_timezones (
                iana_key, label, fv_tz, gmt_offset, dst_enable
            ) VALUES ($1, $2, $3, $4, $5)
            ON CONFLICT (iana_key) DO UPDATE
            SET label      = EXCLUDED.label,
                fv_tz      = EXCLUDED.fv_tz,
                gmt_offset = EXCLUDED.gmt_offset,
                dst_enable = EXCLUDED.dst_enable,
                updated_at = NOW();";

    foreach ($map as $iana_key => $row) {
        pg_query_params($conn_pg, $sql, [
            strtolower(str_replace('-', '_', trim($iana_key))),
            $row['label'],
            $row['fv_tz'],
            $row['gmt_offset'],
            $row['dst_enable'],
        ]);
    }
}

function seed_fanvil_languages($conn_pg, array $map): void {
    $sql = "INSERT INTO public.provision_fanvil_languages (
                lang_key, label, fv_lang, lang_code, fusion_tag
            ) VALUES ($1, $2, $3, $4, $5)
            ON CONFLICT (lang_key) DO UPDATE
            SET label      = EXCLUDED.label,
                fv_lang    = EXCLUDED.fv_lang,
                lang_code  = EXCLUDED.lang_code,
                fusion_tag = EXCLUDED.fusion_tag,
                updated_at = NOW();";

    foreach ($map as $lang_key => $row) {
        pg_query_params($conn_pg, $sql, [
            strtolower(str_replace('_', '-', trim($lang_key))),
            $row['label'],
            $row['fv_lang'],
            $row['lang_code'],
            $row['fusion_tag'],
        ]);
    }
}

function seed_yealink_languages($conn_pg, array $map): void {
    $sql = "INSERT INTO public.provision_yealink_languages (
                lang_key, label, yl_lang, lang_code, fusion_tag
            ) VALUES ($1, $2, $3, $4, $5)
            ON CONFLICT (lang_key) DO UPDATE
            SET label      = EXCLUDED.label,
                yl_lang    = EXCLUDED.yl_lang,
                lang_code  = EXCLUDED.lang_code,
                fusion_tag = EXCLUDED.fusion_tag,
                updated_at = NOW();";

    foreach ($map as $lang_key => $row) {
        pg_query_params($conn_pg, $sql, [
            strtolower(str_replace('_', '-', trim($lang_key))),
            $row['label'],
            $row['yl_lang'],
            $row['lang_code'],
            $row['fusion_tag'],
        ]);
    }
}

function resolve_yealink_language_from_db($conn_pg, array $account_doc, array $fallback_map): array {
    $candidates = [
        $account_doc['language'] ?? null,
        $account_doc['ui_language'] ?? null,
        $account_doc['prefs']['language'] ?? null,
    ];

    $key = 'auto';
    foreach ($candidates as $candidate) {
        if (is_string($candidate) && trim($candidate) !== '') {
            $key = strtolower(str_replace('_', '-', trim($candidate)));
            break;
        }
    }

    if ($conn_pg) {
        $sql = "SELECT lang_key, label, yl_lang, lang_code, fusion_tag
                FROM public.provision_yealink_languages
                WHERE lang_key = $1 AND is_active = TRUE
                LIMIT 1;";
        $res = @pg_query_params($conn_pg, $sql, [$key]);
        if ($res && pg_num_rows($res) > 0) {
            return pg_fetch_assoc($res);
        }
    }

    return $fallback_map[$key] ?? $fallback_map['auto'];
}

function resolve_grandstream_language_from_db($conn_pg, array $account_doc, array $fallback_map): array {
    $candidates = [
        $account_doc['language'] ?? null,
        $account_doc['ui_language'] ?? null,
        $account_doc['prefs']['language'] ?? null,
    ];

    $key = 'auto';
    foreach ($candidates as $candidate) {
        if (is_string($candidate) && trim($candidate) !== '') {
            $key = strtolower(str_replace('_', '-', trim($candidate)));
            break;
        }
    }

    if ($conn_pg) {
        $sql = "SELECT lang_key, label, lang_code, sip_lang, fusion_tag
                FROM public.provision_grandstream_languages
                WHERE lang_key = $1 AND is_active = TRUE
                LIMIT 1;";
        $res = @pg_query_params($conn_pg, $sql, [$key]);
        if ($res && pg_num_rows($res) > 0) {
            return pg_fetch_assoc($res);
        }
    }

    return $fallback_map[$key] ?? $fallback_map['auto'];
}

function seed_grandstream_timezones($conn_pg, array $map): void {
    $sql = "INSERT INTO public.provision_grandstream_timezones (iana_key, label, gmt_offset, tz_value)
            VALUES ($1, $2, $3, $4)
            ON CONFLICT (iana_key) DO UPDATE
            SET label      = EXCLUDED.label,
                gmt_offset = EXCLUDED.gmt_offset,
                tz_value   = EXCLUDED.tz_value,
                updated_at = NOW();";

    foreach ($map as $iana_key => $row) {
        pg_query_params($conn_pg, $sql, [
            strtolower(trim($iana_key)),
            $row['label'],
            $row['gmt_offset'],
            $row['tz_value'],
        ]);
    }
}

function seed_grandstream_languages($conn_pg, array $map): void {
    $sql = "INSERT INTO public.provision_grandstream_languages (
                lang_key, label, lang_code, sip_lang, fusion_tag
            ) VALUES ($1, $2, $3, $4, $5)
            ON CONFLICT (lang_key) DO UPDATE
            SET label      = EXCLUDED.label,
                lang_code  = EXCLUDED.lang_code,
                sip_lang   = EXCLUDED.sip_lang,
                fusion_tag = EXCLUDED.fusion_tag,
                updated_at = NOW();";

    foreach ($map as $lang_key => $row) {
        pg_query_params($conn_pg, $sql, [
            strtolower(str_replace('_', '-', trim($lang_key))),
            $row['label'],
            $row['lang_code'],
            $row['sip_lang'],
            $row['fusion_tag'],
        ]);
    }
}

function resolve_yealink_tz_from_db($conn_pg, ?string $account_tz, array $fallback_map): array {
    $key = strtolower(str_replace('-', '_', trim((string)$account_tz)));
    if ($key === '') {
        $key = 'auto';
    }

    if ($conn_pg) {
        $sql = "SELECT tz_offset, tz_name, dst_enable, dst_type
                FROM public.provision_yealink_timezones
                WHERE iana_key = $1 AND is_active = TRUE
                LIMIT 1;";
        $res = @pg_query_params($conn_pg, $sql, [$key]);
        if ($res && pg_num_rows($res) > 0) {
            return pg_fetch_assoc($res);
        }
    }

    return $fallback_map[$key] ?? $fallback_map['auto'];
}


function seed_yealink_timezones($conn_pg, array $map): void {
    $sql = "INSERT INTO public.provision_yealink_timezones (
                iana_key, label, tz_offset, tz_name, dst_enable, dst_type
            ) VALUES ($1, $2, $3, $4, $5, $6)
            ON CONFLICT (iana_key) DO UPDATE
            SET label      = EXCLUDED.label,
                tz_offset  = EXCLUDED.tz_offset,
                tz_name    = EXCLUDED.tz_name,
                dst_enable = EXCLUDED.dst_enable,
                dst_type   = EXCLUDED.dst_type,
                updated_at = NOW();";

    foreach ($map as $iana_key => $row) {
        pg_query_params($conn_pg, $sql, [
            strtolower(str_replace('-', '_', trim($iana_key))),
            $row['label'],
            $row['tz_offset'],
            $row['tz_name'],
            $row['dst_enable'],
            $row['dst_type'],
        ]);
    }
}

function resolve_account_timezone(array $account_doc, string $fallback = 'America/Santo_Domingo'): string {
    $raw = trim((string)($account_doc['timezone'] ?? ''));
    if ($raw === '') {
        return $fallback;
    }

    try {
        new DateTimeZone($raw);
        return $raw;
    } catch (Exception $e) {
        return $fallback;
    }
}

function upsert_domain_timezone($conn_pg, string $domain_uuid, string $timezone): void {
    $category    = 'domain';
    $subcategory = 'time_zone';
    $name        = 'name';

    $sql_check = "SELECT domain_setting_uuid
                  FROM public.v_domain_settings
                  WHERE domain_uuid = $1
                    AND domain_setting_category = $2
                    AND domain_setting_subcategory = $3
                  LIMIT 1;";
    $res = safe_sql_exec($conn_pg, $sql_check, [$domain_uuid, $category, $subcategory]);

    if ($res && pg_num_rows($res) > 0) {
        $sql_upd = "UPDATE public.v_domain_settings
                    SET domain_setting_value = $1,
                        domain_setting_enabled = true
                    WHERE domain_uuid = $2
                      AND domain_setting_category = $3
                      AND domain_setting_subcategory = $4;";
        safe_sql_exec($conn_pg, $sql_upd, [$timezone, $domain_uuid, $category, $subcategory]);
        return;
    }

    $sql_ins = "INSERT INTO public.v_domain_settings (
                    domain_uuid,
                    domain_setting_uuid,
                    domain_setting_category,
                    domain_setting_subcategory,
                    domain_setting_name,
                    domain_setting_value,
                    domain_setting_order,
                    domain_setting_enabled,
                    domain_setting_description
                ) VALUES ($1, $2, $3, $4, $5, $6, 0, true, 'synced from kazoo account webhook');";
    safe_sql_exec($conn_pg, $sql_ins, [
        $domain_uuid,
        new_uuid(),
        $category,
        $subcategory,
        $name,
        $timezone,
    ]);
}
function resolve_grandstream_tz_from_db($conn_pg, ?string $account_tz, array $fallback_map): string {
    static $cache = [];

    $key = strtolower(trim((string)$account_tz));
    if ($key === '') {
        $key = 'auto';
    }

    if (isset($cache[$key])) {
        return $cache[$key];
    }

    if ($conn_pg) {
        $sql = "SELECT tz_value
                FROM public.provision_grandstream_timezones
                WHERE iana_key = $1 AND is_active = TRUE
                LIMIT 1;";
        $res = @pg_query_params($conn_pg, $sql, [$key]);
        if ($res && pg_num_rows($res) > 0) {
            $row = pg_fetch_assoc($res);
            if (!empty($row['tz_value'])) {
                return $cache[$key] = (string)$row['tz_value'];
            }
        }
    }

    if (isset($fallback_map[$key]['tz_value'])) {
        return $cache[$key] = (string)$fallback_map[$key]['tz_value'];
    }

    return $cache[$key] = 'auto';
}


function upsert_domain_setting_value(
    $conn_pg,
    string $domain_uuid,
    string $category,
    string $subcategory,
    string $name,
    string $setting_value,
    string $type = 'text',
    string $description = 'synced from kazoo account webhook'
): void {
    // 1. Intentar actualizar si ya existe el setting del dominio
    $sql_upd = "UPDATE public.v_domain_settings
                SET domain_setting_value = $1,
                    domain_setting_name = $2,
                    domain_setting_enabled = true
                WHERE domain_uuid = $3
                  AND domain_setting_category = $4
                  AND domain_setting_subcategory = $5;";

    $res_upd = safe_sql_exec($conn_pg, $sql_upd, [
        $setting_value,
        $name,
//        $type,
        $domain_uuid,
        $category,
        $subcategory,
    ]);

    if ($res_upd && pg_affected_rows($res_upd) > 0) {
        return;
    }

    // 2. Si no existía, insertar la fila nueva
    $sql_ins = "INSERT INTO public.v_domain_settings (
                    domain_uuid,
                    domain_setting_uuid,
                    domain_setting_category,
                    domain_setting_subcategory,
                    domain_setting_name,
                    domain_setting_value,
                    domain_setting_order,
                    domain_setting_enabled,
                    domain_setting_description
                ) VALUES ($1, $2, $3, $4, $5, $6, 0, true, $7);";

    safe_sql_exec($conn_pg, $sql_ins, [
        $domain_uuid,
        new_uuid(),
        $category,
        $subcategory,
        $name,
        $setting_value,
        $description,
    ]);
}


function provisioner($wh_action,$wh_type,$account_id,$device_id,$row_doc) {

$json = ["id" => $device_id , "type" => $wh_type , "action" => $wh_action , "account_id" => $account_id ];







//$account_id = $json['account_id'];




$account_db = str_replace('/','%2F',_get_account_db($account_id));



//$conn = "http://" . $couch_user . ':' . $couch_pass . '@' . $couch_host . ':' . $couch_port ;
$device = $device_id;

$command_dev = "curl -s ". $conn . '/'  . $account_db . '/' . $device . '| python3 -mjson.tool' ;
//$document = shell_exec($command_dev);

$result_dev[] = [];//json_decode($document,true);



$account = $account_id;


$command_acc = "curl -s ". $conn . '/'  . $account_db . '/' . $account . '| python3 -mjson.tool' ;
//$document_acc = shell_exec($command_acc);

$result_acc[] = [] ; //json_decode($document_acc,true);


$request_data_account  = $row_doc;
$request_data_user  = $row_doc ;
$request_data_device  = $row_doc;

$other_uuid = trim(file_get_contents('/proc/sys/kernel/random/uuid'));


$grandstream_volume_profiles = [
    'default' => [
        'scale_mode' => 'signed', // -100 => min, 0 => default, +100 => max
        'speaker'    => ['min' => 0, 'max' => 10, 'default' => 5, 'step' => 1],
        'handset'    => ['min' => 0, 'max' => 10, 'default' => 5, 'step' => 1],
        'headset'    => ['min' => 0, 'max' => 10, 'default' => 5, 'step' => 1],
        'ringer'     => ['min' => 0, 'max' => 10, 'default' => 5, 'step' => 1],
    ],
    'gxp' => [
        'scale_mode' => 'signed',
        'speaker'    => ['min' => 0, 'max' => 10, 'default' => 5, 'step' => 1],
        'handset'    => ['min' => 0, 'max' => 10, 'default' => 5, 'step' => 1],
        'headset'    => ['min' => 0, 'max' => 10, 'default' => 5, 'step' => 1],
        'ringer'     => ['min' => 0, 'max' => 10, 'default' => 5, 'step' => 1],
    ],
    // Ajusta si tu firmware GRP / HT usa otro rango o escala
    'grp' => [
        'scale_mode' => 'signed',
        'speaker'    => ['min' => 0, 'max' => 10, 'default' => 6, 'step' => 1],
        'handset'    => ['min' => 0, 'max' => 10, 'default' => 6, 'step' => 1],
        'headset'    => ['min' => 0, 'max' => 10, 'default' => 6, 'step' => 1],
        'ringer'     => ['min' => 0, 'max' => 10, 'default' => 6, 'step' => 1],
    ],
    'ht' => [
        'scale_mode' => 'signed',
        'speaker'    => ['min' => 0, 'max' => 10, 'default' => 5, 'step' => 1],
        'handset'    => ['min' => 0, 'max' => 10, 'default' => 5, 'step' => 1],
        'headset'    => ['min' => 0, 'max' => 10, 'default' => 5, 'step' => 1],
        'ringer'     => ['min' => 0, 'max' => 10, 'default' => 5, 'step' => 1],
    ],
];


$yealink_t2x_volume_profile = [
    'scale_mode' => 'signed', // -100 => min (0), 0 => default (8), +100 => max (15)
    'spk_vol' => [
        'speaker' => ['min' => 0, 'max' => 15, 'default' => 8, 'step' => 1],
        'handset' => ['min' => 0, 'max' => 15, 'default' => 8, 'step' => 1],
        'headset' => ['min' => 0, 'max' => 15, 'default' => 8, 'step' => 1],
    ],
    'tone_vol' => [
        'speaker' => ['min' => 0, 'max' => 15, 'default' => 8, 'step' => 1],
        'handset' => ['min' => 0, 'max' => 15, 'default' => 8, 'step' => 1],
        'headset' => ['min' => 0, 'max' => 15, 'default' => 8, 'step' => 1],
    ],
];

$polycom_volume_profiles = [
    'default' => [
        'scale_mode' => 'signed', // -100 => min, 0 => default, +100 => max
        'speaker' => ['min' => 0, 'max' => 15, 'default' => 8, 'step' => 1],
        'handset' => ['min' => 0, 'max' => 15, 'default' => 8, 'step' => 1],
        'headset' => ['min' => 0, 'max' => 15, 'default' => 8, 'step' => 1],
    ],
    // Ajusta si tu plantilla UCS usa otra escala o rangos por familia (p. ej. VVX)
    'vvx' => [
        'scale_mode' => 'signed',
        'speaker' => ['min' => 0, 'max' => 15, 'default' => 8, 'step' => 1],
        'handset' => ['min' => 0, 'max' => 15, 'default' => 8, 'step' => 1],
        'headset' => ['min' => 0, 'max' => 15, 'default' => 8, 'step' => 1],
    ],
];

$polycom_timezones = [
    'auto' => [
        'label'       => 'Automatic / Default',
        'gmt_offset'  => '0',
        'dst_enable'  => '0',
    ],
    'america/santo_domingo' => [
        'label'       => 'Atlantic Standard Time (Republica Dominicana)',
        'gmt_offset'  => '-14400',
        'dst_enable'  => '0',
    ],
    'america/puerto_rico' => [
        'label'       => 'Atlantic Standard Time',
        'gmt_offset'  => '-14400',
        'dst_enable'  => '0',
    ],
    'america/new_york' => [
        'label'       => 'Eastern Time (US & Canada)',
        'gmt_offset'  => '-18000',
        'dst_enable'  => '1',
    ],
    'america/chicago' => [
        'label'       => 'Central Time (US & Canada)',
        'gmt_offset'  => '-21600',
        'dst_enable'  => '1',
    ],
    'america/denver' => [
        'label'       => 'Mountain Time (US & Canada)',
        'gmt_offset'  => '-25200',
        'dst_enable'  => '1',
    ],
    'america/los_angeles' => [
        'label'       => 'Pacific Time (US & Canada)',
        'gmt_offset'  => '-28800',
        'dst_enable'  => '1',
    ],
    'europe/london' => [
        'label'       => 'GMT / BST (London)',
        'gmt_offset'  => '0',
        'dst_enable'  => '1',
    ],
    'europe/madrid' => [
        'label'       => 'Central European Time (Madrid / Paris / Berlin)',
        'gmt_offset'  => '3600',
        'dst_enable'  => '1',
    ],
    'europe/athens' => [
        'label'       => 'Eastern European Time (Athens / Helsinki)',
        'gmt_offset'  => '7200',
        'dst_enable'  => '1',
    ],
];

$polycom_languages = [
    'auto' => [
        'label'            => 'Automatic / Default',
        'display_language' => 'English_United_States',
        'lang_code'        => 'en',
        'fusion_tag'       => 'en-us',
    ],
    'en-us' => [
        'label'            => 'English (US)',
        'display_language' => 'English_United_States',
        'lang_code'        => 'en',
        'fusion_tag'       => 'en-us',
    ],
    'es-do' => [
        'label'            => 'Spanish (Dominican Republic)',
        'display_language' => 'Spanish_Spain',
        'lang_code'        => 'es',
        'fusion_tag'       => 'es-do',
    ],
    'es-es' => [
        'label'            => 'Spanish (Spain)',
        'display_language' => 'Spanish_Spain',
        'lang_code'        => 'es',
        'fusion_tag'       => 'es-es',
    ],
    'fr-fr' => [
        'label'            => 'French (France)',
        'display_language' => 'French_France',
        'lang_code'        => 'fr',
        'fusion_tag'       => 'fr-fr',
    ],
    'pt-br' => [
        'label'            => 'Portuguese (Brazil)',
        'display_language' => 'Portuguese_Brazil',
        'lang_code'        => 'pt',
        'fusion_tag'       => 'pt-br',
    ],
];

$fanvil_languages = [
    'auto' => [
        'label'      => 'Automatic / Default',
        'fv_lang'    => 'en',
        'lang_code'  => 'en',
        'fusion_tag' => 'en-us',
    ],
    'en-us' => [
        'label'      => 'English (US)',
        'fv_lang'    => 'en',
        'lang_code'  => 'en',
        'fusion_tag' => 'en-us',
    ],
    'es-do' => [
        'label'      => 'Spanish (Dominican Republic)',
        'fv_lang'    => 'es',
        'lang_code'  => 'es',
        'fusion_tag' => 'es-do',
    ],
    'es-es' => [
        'label'      => 'Spanish (Spain)',
        'fv_lang'    => 'es',
        'lang_code'  => 'es',
        'fusion_tag' => 'es-es',
    ],
    'fr-fr' => [
        'label'      => 'French (France)',
        'fv_lang'    => 'fr',
        'lang_code'  => 'fr',
        'fusion_tag' => 'fr-fr',
    ],
    'pt-br' => [
        'label'      => 'Portuguese (Brazil)',
        'fv_lang'    => 'pt',
        'lang_code'  => 'pt',
        'fusion_tag' => 'pt-br',
    ],
];


$fanvil_timezones = [
    'auto' => [
        'label'       => 'Automatic (NTP / DHCP)',
        'fv_tz'       => 'auto',
        'gmt_offset'  => '0',
        'dst_enable'  => '0',
    ],
    'america/santo_domingo' => [
        'label'       => 'Atlantic Standard Time (Republica Dominicana)',
        'fv_tz'       => 'GMT-04:00',
        'gmt_offset'  => '-4',
        'dst_enable'  => '0',
    ],
    'america/puerto_rico' => [
        'label'       => 'Atlantic Standard Time',
        'fv_tz'       => 'GMT-04:00',
        'gmt_offset'  => '-4',
        'dst_enable'  => '0',
    ],
    'america/new_york' => [
        'label'       => 'Eastern Time (US & Canada)',
        'fv_tz'       => 'GMT-05:00',
        'gmt_offset'  => '-5',
        'dst_enable'  => '1',
    ],
    'america/chicago' => [
        'label'       => 'Central Time (US & Canada)',
        'fv_tz'       => 'GMT-06:00',
        'gmt_offset'  => '-6',
        'dst_enable'  => '1',
    ],
    'america/denver' => [
        'label'       => 'Mountain Time (US & Canada)',
        'fv_tz'       => 'GMT-07:00',
        'gmt_offset'  => '-7',
        'dst_enable'  => '1',
    ],
    'america/los_angeles' => [
        'label'       => 'Pacific Time (US & Canada)',
        'fv_tz'       => 'GMT-08:00',
        'gmt_offset'  => '-8',
        'dst_enable'  => '1',
    ],
    'europe/london' => [
        'label'       => 'GMT / BST (London)',
        'fv_tz'       => 'GMT+00:00',
        'gmt_offset'  => '0',
        'dst_enable'  => '1',
    ],
    'europe/madrid' => [
        'label'       => 'Central European Time (Madrid / Paris / Berlin)',
        'fv_tz'       => 'GMT+01:00',
        'gmt_offset'  => '+1',
        'dst_enable'  => '1',
    ],
    'europe/athens' => [
        'label'       => 'Eastern European Time (Athens / Helsinki)',
        'fv_tz'       => 'GMT+02:00',
        'gmt_offset'  => '+2',
        'dst_enable'  => '1',
    ],
];

$yealink_languages = [
    'auto' => [
        'label'      => 'Automatic / Default',
        'yl_lang'    => 'English',
        'lang_code'  => 'en',
        'fusion_tag' => 'en-us',
    ],
    'en-us' => [
        'label'      => 'English (US)',
        'yl_lang'    => 'English',
        'lang_code'  => 'en',
        'fusion_tag' => 'en-us',
    ],
    'es-do' => [
        'label'      => 'Spanish (Dominican Republic)',
        'yl_lang'    => 'Spanish',
        'lang_code'  => 'es',
        'fusion_tag' => 'es-do',
    ],
    'es-es' => [
        'label'      => 'Spanish (Spain)',
        'yl_lang'    => 'Spanish',
        'lang_code'  => 'es',
        'fusion_tag' => 'es-es',
    ],
    'es-mx' => [
        'label'      => 'Spanish (Mexico)',
        'yl_lang'    => 'Spanish',
        'lang_code'  => 'es',
        'fusion_tag' => 'es-mx',
    ],
    'fr-fr' => [
        'label'      => 'French (France)',
        'yl_lang'    => 'French',
        'lang_code'  => 'fr',
        'fusion_tag' => 'fr-fr',
    ],
    'pt-br' => [
        'label'      => 'Portuguese (Brazil)',
        'yl_lang'    => 'Portuguese',
        'lang_code'  => 'pt',
        'fusion_tag' => 'pt-br',
    ],
    'de-de' => [
        'label'      => 'German ()',
        'yl_lang'    => 'German',
        'lang_code'  => 'de',
        'fusion_tag' => 'de-de',
    ],
    'ru-ru' => [
        'label'      => 'Russian ()',
        'yl_lang'    => 'Russian',
        'lang_code'  => 'ru',
        'fusion_tag' => 'ru-ru',
    ],
    'nl-be' => [
        'label'      => 'Dutch ()',
        'yl_lang'    => 'Dutch',
        'lang_code'  => 'nl',
        'fusion_tag' => 'nl-be',
    ],
];


$grandstream_languages = [
    'auto' => [
        'label'      => 'Automatic / Default',
        'yl_lang'    => 'English',
        'lang_code'  => 'en',
        'fusion_tag' => 'en-us',
    ],
    'en-us' => [
        'label'      => 'English (US)',
        'yl_lang'    => 'English',
        'lang_code'  => 'en',
        'fusion_tag' => 'en-us',
    ],
    'es-do' => [
        'label'      => 'Spanish (Dominican Republic)',
        'yl_lang'    => 'Spanish',
        'lang_code'  => 'es',
        'fusion_tag' => 'es-do',
    ],
    'es-es' => [
        'label'      => 'Spanish (Spain)',
        'yl_lang'    => 'Spanish',
        'lang_code'  => 'es',
        'fusion_tag' => 'es-es',
    ],
    'es-mx' => [
        'label'      => 'Spanish (Mexico)',
        'yl_lang'    => 'Spanish',
        'lang_code'  => 'es',
        'fusion_tag' => 'es-mx',
    ],
    'fr-fr' => [
        'label'      => 'French (France)',
        'yl_lang'    => 'French',
        'lang_code'  => 'fr',
        'fusion_tag' => 'fr-fr',
    ],
    'pt-br' => [
        'label'      => 'Portuguese (Brazil)',
        'yl_lang'    => 'Portuguese',
        'lang_code'  => 'pt',
        'fusion_tag' => 'pt-br',
    ],
    'de-de' => [
        'label'      => 'German ()',
        'yl_lang'    => 'German',
        'lang_code'  => 'de',
        'fusion_tag' => 'de-de',
    ],
    'ru-ru' => [
        'label'      => 'Russian ()',
        'yl_lang'    => 'Russian',
        'lang_code'  => 'ru',
        'fusion_tag' => 'ru-ru',
    ],
    'nl-be' => [
        'label'      => 'Dutch ()',
        'yl_lang'    => 'Dutch',
        'lang_code'  => 'nl',
        'fusion_tag' => 'nl-be',
    ],
];

$yealink_timezones = [
    'auto' => [
        'label'        => 'Automatic (NTP / DHCP)',
        'tz_offset'    => '0',
        'tz_name'      => 'UTC',
        'dst_enable'   => '0',
        'dst_type'     => '0',
    ],
    'america/santo_domingo' => [
        'label'        => 'Atlantic Standard Time (Republica Dominicana)',
        'tz_offset'    => '-4',
        'tz_name'      => 'AST',
        'dst_enable'   => '0',
        'dst_type'     => '0',
    ],
    'america/puerto_rico' => [
        'label'        => 'Atlantic Standard Time',
        'tz_offset'    => '-4',
        'tz_name'      => 'AST',
        'dst_enable'   => '0',
        'dst_type'     => '0',
    ],
    'america/new_york' => [
        'label'        => 'Eastern Time (US & Canada)',
        'tz_offset'    => '-5',
        'tz_name'      => 'EST5EDT',
        'dst_enable'   => '1',
        'dst_type'     => '1',
    ],
    'america/chicago' => [
        'label'        => 'Central Time (US & Canada)',
        'tz_offset'    => '-6',
        'tz_name'      => 'CST6CDT',
        'dst_enable'   => '1',
        'dst_type'     => '1',
    ],
    'america/denver' => [
        'label'        => 'Mountain Time (US & Canada)',
        'tz_offset'    => '-7',
        'tz_name'      => 'MST7MDT',
        'dst_enable'   => '1',
        'dst_type'     => '1',
    ],
    'america/phoenix' => [
        'label'        => 'Mountain Time (Arizona, no DST)',
        'tz_offset'    => '-7',
        'tz_name'      => 'MST',
        'dst_enable'   => '0',
        'dst_type'     => '0',
    ],
    'america/los_angeles' => [
        'label'        => 'Pacific Time (US & Canada)',
        'tz_offset'    => '-8',
        'tz_name'      => 'PST8PDT',
        'dst_enable'   => '1',
        'dst_type'     => '1',
    ],
    'europe/london' => [
        'label'        => 'GMT / BST (London)',
        'tz_offset'    => '0',
        'tz_name'      => 'GMT0BST',
        'dst_enable'   => '1',
        'dst_type'     => '1',
    ],
    'europe/madrid' => [
        'label'        => 'Central European Time (Madrid / Paris / Berlin)',
        'tz_offset'    => '+1',
        'tz_name'      => 'CET-1CEST',
        'dst_enable'   => '1',
        'dst_type'     => '1',
    ],
    'europe/athens' => [
        'label'        => 'Eastern European Time (Athens / Helsinki)',
        'tz_offset'    => '+2',
        'tz_name'      => 'EET-2EEST',
        'dst_enable'   => '1',
        'dst_type'     => '1',
    ],
];

$grandstream_timezones = [
    'auto' => [
        'label'      => 'Automatic',
        'gmt_offset' => null,
        'tz_value'   => 'auto',
    ],
    'pacific/midway' => [
        'label'      => 'GMT-11:00 (Midway Island, Samoa)',
        'gmt_offset' => '-11:00',
        'tz_value'   => 'TAB+11',
    ],
    'pacific/honolulu' => [
        'label'      => 'GMT-10:00 (US Hawaiian Time)',
        'gmt_offset' => '-10:00',
        'tz_value'   => 'HAW10',
    ],
    'america/anchorage' => [
        'label'      => 'GMT-9:00 (US Alaska Time)',
        'gmt_offset' => '-09:00',
        'tz_value'   => 'AKST9AKDT',
    ],
    'america/los_angeles' => [
        'label'      => 'GMT-8:00 (US Pacific Time, Los Angeles)',
        'gmt_offset' => '-08:00',
        'tz_value'   => 'PST8PDT',
    ],
    'america/tijuana' => [
        'label'      => 'GMT-08:00 (Baja California)',
        'gmt_offset' => '-08:00',
        'tz_value'   => 'PST8PDT,M3.2.0,M11.1.0',
    ],
    'america/denver' => [
        'label'      => 'GMT-07:00 (US Mountain Time, Denver)',
        'gmt_offset' => '-07:00',
        'tz_value'   => 'MST7MDT',
    ],
    'america/phoenix' => [
        'label'      => 'GMT-07:00 (Mountain Time (Arizona, no DST))',
        'gmt_offset' => '-07:00',
        'tz_value'   => 'MST7',
    ],
    'america/chihuahua' => [
        'label'      => 'GMT-07:00 (Chihuahua, La Paz, Mazatlan)',
        'gmt_offset' => '-07:00',
        'tz_value'   => 'MST7MDT,M4.1.0,M10.5.0',
    ],
    'america/chicago' => [
        'label'      => 'GMT-06:00 (Central Time)',
        'gmt_offset' => '-06:00',
        'tz_value'   => 'CST6CDT',
    ],
    'america/guatemala' => [
        'label'      => 'GMT-06:00 (Central America)',
        'gmt_offset' => '-06:00',
        'tz_value'   => 'CST+6',
    ],
    'america/mexico_city' => [
        'label'      => 'GMT-06:00 (Guadalajara, Mexico City, Monterrey)',
        'gmt_offset' => '-06:00',
        'tz_value'   => 'CST6CDT,M4.1.0,M10.5.0',
    ],
    'america/new_york' => [
        'label'      => 'GMT-05:00 (Eastern Time)',
        'gmt_offset' => '-05:00',
        'tz_value'   => 'EST5EDT',
    ],
    'america/santo_domingo' => [
        'label'      => 'GMT-05:00 (Eastern Time without daylight saving)',
        'gmt_offset' => '-05:00',
        'tz_value'   => 'EST5',
    ],
    'america/caracas' => [
        'label'      => 'GMT-04:30 (Caracas)',
        'gmt_offset' => '-04:30',
        'tz_value'   => 'TZf+4:30',
    ],
    'america/puerto_rico' => [
        'label'      => 'GMT-04:00 (Atlantic Time)',
        'gmt_offset' => '-04:00',
        'tz_value'   => 'AST4ADT',
    ],
    'america/moncton' => [
        'label'      => 'GMT-04:00 (Atlantic Time (New Brunswick))',
        'gmt_offset' => '-04:00',
        'tz_value'   => 'AST4ADT,M3.2.0,M11.1.0',
    ],
    'america/santiago' => [
        'label'      => 'GMT-04:00 (Santiago, Chile)',
        'gmt_offset' => '-04:00',
        'tz_value'   => 'CLT4CLST,M9.1.6/24:00,M4.1.6/24:00',
    ],
    'america/st_johns' => [
        'label'      => 'GMT-03:30 (Newfoundland Time)',
        'gmt_offset' => '-03:30',
        'tz_value'   => 'NST+3:30NDT+2:30,M3.2.0/02:00:00,M11.1.0/02:00:00',
    ],
    'america/godthab' => [
        'label'      => 'GMT-03:00 (Greenland)',
        'gmt_offset' => '-03:00',
        'tz_value'   => 'TZK+3',
    ],
    'america/sao_paulo' => [
        'label'      => 'GMT-03:00 (Brazil, Sao Paulo)',
        'gmt_offset' => '-03:00',
        'tz_value'   => 'BRST+3BRDT+2,M11.1.0,M2.3.0',
    ],
    'america/argentina/buenos_aires' => [
        'label'      => 'GMT-02:00 (Argentina)',
        'gmt_offset' => '-02:00',
        'tz_value'   => 'UTC+3',
    ],
    'atlantic/south_georgia' => [
        'label'      => 'GMT-02:00 (Mid-Atlantic)',
        'gmt_offset' => '-02:00',
        'tz_value'   => 'TZL+2',
    ],
    'atlantic/cape_verde' => [
        'label'      => 'GMT-01:00 (Azores, Cape Verdi Is.)',
        'gmt_offset' => '-01:00',
        'tz_value'   => 'TZM+1',
    ],
    'atlantic/azores' => [
        'label'      => 'GMT (Azores, Portugal)',
        'gmt_offset' => '+00:00',
        'tz_value'   => 'TZM+1TZN+0,M3.4.6/24:00:00,M10.4.0/1:00:00',
    ],
    'africa/casablanca' => [
        'label'      => 'GMT (Edinburgh, Casablanca, Monrovia)',
        'gmt_offset' => '+00:00',
        'tz_value'   => 'TZN+0',
    ],
    'europe/london' => [
        'label'      => 'GMT (London, Great Britain)',
        'gmt_offset' => '+00:00',
        'tz_value'   => 'GMT+0BST-1,M3.5.0/01:00:00,M10.5.0/02:00:00',
    ],
    'europe/lisbon' => [
        'label'      => 'GMT (Lisbon, Portugal)',
        'gmt_offset' => '+00:00',
        'tz_value'   => 'WET-0WEST-1,M3.5.0/01:00:00,M10.5.0/02:00:00',
    ],
    'europe/dublin' => [
        'label'      => 'GMT (Dublin, Ireland)',
        'gmt_offset' => '+00:00',
        'tz_value'   => 'GMT+0IST-1,M3.5.0/01:00:00,M10.5.0/02:00:00',
    ],
    'europe/madrid' => [
        'label'      => 'GMT+01:00 (Paris, Vienna, Warsaw, Roma, Madrid, Prague, Berlin, Budapest, Amsterdam, Belgium)',
        'gmt_offset' => '+01:00',
        'tz_value'   => 'CET-1CEST-2,M3.5.0/02:00:00,M10.5.0/03:00:00',
    ],
    'africa/cairo' => [
        'label'      => 'GMT+02:00 (Cairo, Egypt)',
        'gmt_offset' => '+02:00',
        'tz_value'   => 'TZP-2',
    ],
    'asia/jerusalem' => [
        'label'      => 'GMT+02:00 (Israel)',
        'gmt_offset' => '+02:00',
        'tz_value'   => 'EET-2EEST-3,M3.4.5/02:00:00,M10.4.0/02:00:00',
    ],
    'europe/athens' => [
        'label'      => 'GMT+02:00 (Helsinki, Athens, Tallinn, Bucharest)',
        'gmt_offset' => '+02:00',
        'tz_value'   => 'EET-2EEST-3,M3.5.0/03:00:00,M10.4.0/04:00:00',
    ],
    'europe/kyiv' => [
        'label'      => 'GMT+02:00 (Kyiv, Ukraine)',
        'gmt_offset' => '+02:00',
        'tz_value'   => 'EET-2EEST,M3.5.0/3,M10.5.0/4',
    ],
    'asia/riyadh' => [
        'label'      => 'GMT+03:00 (Kuwait, Baghdad, Istanbul, Nairobi)',
        'gmt_offset' => '+03:00',
        'tz_value'   => 'TZQ-3',
    ],
    'europe/moscow' => [
        'label'      => 'GMT+03:00 (Moscow, Russia)',
        'gmt_offset' => '+03:00',
        'tz_value'   => 'MSK-3',
    ],
    'asia/tehran' => [
        'label'      => 'GMT+03:00 (Tehran)',
        'gmt_offset' => '+03:00',
        'tz_value'   => 'IRST-3:30IRDT-4:30,M3.3.5/24:00:00,M9.3.0/24:00:00',
    ],
    'asia/dubai' => [
        'label'      => 'GMT+04:00 (Abu Dhabi, Baku)',
        'gmt_offset' => '+04:00',
        'tz_value'   => 'TZR-4',
    ],
    'asia/karachi' => [
        'label'      => 'GMT+05:00 (Islamabad, Ekaterinburg, Karachi, Tashkent)',
        'gmt_offset' => '+05:00',
        'tz_value'   => 'TZS-5',
    ],
    'asia/kolkata' => [
        'label'      => 'GMT+05:30 (Chennai, New Delhi, Mumbai)',
        'gmt_offset' => '+05:30',
        'tz_value'   => 'TZT-5:30',
    ],
    'asia/kathmandu' => [
        'label'      => 'GMT+05:45 (Kathmandu)',
        'gmt_offset' => '+05:45',
        'tz_value'   => 'TZU-5:45',
    ],
    'asia/dhaka' => [
        'label'      => 'GMT+06:00 (Almaty, Astana, Dhaka, Novosibirsk)',
        'gmt_offset' => '+06:00',
        'tz_value'   => 'TZV-6',
    ],
    'asia/yangon' => [
        'label'      => 'GMT+06:30 (Rangoon)',
        'gmt_offset' => '+06:30',
        'tz_value'   => 'TZW-6:30',
    ],
    'asia/bangkok' => [
        'label'      => 'GMT+07:00 (Bankok, Hanoi, Krasnoyarsk)',
        'gmt_offset' => '+07:00',
        'tz_value'   => 'TZX-7',
    ],
    'asia/jakarta' => [
        'label'      => 'GMT+07:00 (Jakarta)',
        'gmt_offset' => '+07:00',
        'tz_value'   => 'WIB-7',
    ],
    'asia/shanghai' => [
        'label'      => 'GMT+08:00 (Beijing, Taipei, Kuala Lumpur, Irkutsk)',
        'gmt_offset' => '+08:00',
        'tz_value'   => 'TZY-8',
    ],
    'asia/singapore' => [
        'label'      => 'GMT+08:00 (Singapore)',
        'gmt_offset' => '+08:00',
        'tz_value'   => 'SGT-8',
    ],
    'asia/ulaanbaatar' => [
        'label'      => 'GMT+08:00 (Ulaanbaatar, Mongolia)',
        'gmt_offset' => '+08:00',
        'tz_value'   => 'ULAT-8',
    ],
    'australia/perth' => [
        'label'      => 'GMT+08:00 (Perth)',
        'gmt_offset' => '+08:00',
        'tz_value'   => 'WST-8',
    ],
    'asia/tokyo' => [
        'label'      => 'GMT+09:00 (Japan, Korea, Yakutsk)',
        'gmt_offset' => '+09:00',
        'tz_value'   => 'TZZ-9',
    ],
    'australia/adelaide' => [
        'label'      => 'GMT+09:30 (Adelaide)',
        'gmt_offset' => '+09:30',
        'tz_value'   => 'CST-9:30CDT-10:30,M10.5.0/02:00:00,M3.5.0/03:00:00',
    ],
    'australia/darwin' => [
        'label'      => 'GMT+09:30 (Darwin)',
        'gmt_offset' => '+09:30',
        'tz_value'   => 'CST-9:30',
    ],
    'pacific/guam' => [
        'label'      => 'GMT+10:00 (Guam)',
        'gmt_offset' => '+10:00',
        'tz_value'   => 'TZb-10',
    ],
    'australia/hobart' => [
        'label'      => 'GMT+10:00 (Hobart)',
        'gmt_offset' => '+10:00',
        'tz_value'   => 'EST-10EDT-11,M10.1.0/02:00:00,M4.1.0/03:00:00',
    ],
    'australia/sydney' => [
        'label'      => 'GMT+10:00 (Sydney, Melbourne, Canberra)',
        'gmt_offset' => '+10:00',
        'tz_value'   => 'EST-10EDT-11,M10.1.0/02:00:00,M4.1.0/03:00:00',
    ],
    'australia/brisbane' => [
        'label'      => 'GMT+10:00 (Brisbane)',
        'gmt_offset' => '+10:00',
        'tz_value'   => 'EST-10',
    ],
    'pacific/noumea' => [
        'label'      => 'GMT+11:00 (Magadan, Solomon Is., New Caledonia)',
        'gmt_offset' => '+11:00',
        'tz_value'   => 'TZc-11',
    ],
    'pacific/auckland' => [
        'label'      => 'GMT+12:00 (Auckland, Wellington)',
        'gmt_offset' => '+12:00',
        'tz_value'   => 'NZST-12NZDT-13,M9.4.0/02:00:00,M4.1.0/03:00:00',
    ],
    'pacific/fiji' => [
        'label'      => 'GMT+12:00 (Fiji)',
        'gmt_offset' => '+12:00',
        'tz_value'   => 'FJT-12FJST-13,M11.2.0/02:00:00,M1.2.0/03:00:00',
    ],
    'pacific/tongatapu' => [
        'label'      => 'GMT+13:00 (Nuku\'alofa)',
        'gmt_offset' => '+13:00',
        'tz_value'   => 'TZe-13',
    ],
    'customize' => [
        'label'      => 'Self-Defined Time Zone',
        'gmt_offset' => null,
        'tz_value'   => 'customize',
    ],
    // Nota: GMT-12:00 (TAZ+12) no tiene una zona IANA canónica única equivalente en el bloque;
    // puedes agregar una clave 'etc/gmt+12' si tu Kazoo la usa.
];



$account_couchdb_id = $account_id;

$account_uuid = preg_replace("/(\w{8})(\w{4})(\w{4})(\w{4})(\w{12})/i", "$1-$2-$3-$4-$5", $account_couchdb_id);



//$dbconn = "postgres://" . $user . ":" . $password . "@" . $host . "/" . $database . "?sslmode=require" ;

// En lugar de tu variable $dbconn actual, creamos la conexión nativa:
$host = 'host.name';
$database = 'fusionpbx';
$user = '';
$password = '';


$dbconn = "host=$host dbname=$database user=$user password=$password sslmode=require";
$conn_pg = pg_connect($dbconn);

if (!$conn_pg) {
    file_put_contents("/var/www/html/webhook-data.log", "Error connecting to native PostgreSQL\n", FILE_APPEND);
    exit;
}

$prov_domain =  str_replace('sip','prov',$request_data_account['realm']) ;
$sip_domain =  $request_data_device['sip']['realm'] ;

$auth_doc = '{
  "data": {
      "credentials": "'. $credentials .'",
      "account_name": "master"
  }
}';

$otf_json = '{
   "data":{
    "grandstream_config_server_path": "'. $prov_url .'",
    "http_auth_username": "'. $account .'",
    "http_auth_password": "'. $other_uuid .'"
  }
}';

$cmd_json_auth= 'curl -s -H "Content-Type: application/json" -X PUT ' . $otf_conn . 'user_auth -d ' . "'" . $auth_doc . "'" ;
$json_auth = json_decode(shell_exec($cmd_json_auth),true);
$cmd_json_get= 'curl -s -H "Content-Type: application/json" -H "X-Auth-Token: '. $json_auth['auth_token']. '" -X GET ' . $otf_conn . 'accounts/' . $account ;
$cmd_json_patch = 'curl -s -H "Content-Type: application/json" -H "X-Auth-Token: ' . $json_auth['auth_token'] . '"  -X PATCH ' . $otf_conn . 'accounts/' . $account  .  ' -d ' . "'".  $otf_json  . "'";
//$cmd_json_post = 'curl -s -H "Content-Type: application/json" -X PUT ' . $conn . '/accounts/' . $account . '?rev=' . $json_rev  .  ' -d ' . "'".  $otf_json  . "'";
//$cmd_json_del= 'curl -s -H "Content-Type: application/json" -X DELETE ' . $otf_conn . '/' . $otf_couch_schema . '/'  . $account . '?rev=' . $json_rev  ;

    $sql_settings_prov_check = "SELECT domain_setting_uuid FROM public.v_domain_settings WHERE domain_uuid = $1 AND domain_setting_category = $2 AND domain_setting_subcategory = $3 LIMIT 1;";



//	$sql_settings_prov_check  = "SELECT * from public.v_domain_settings WHERE domain_uuid ='" . $account_uuid . "' AND domain_setting_category='provision' AND domain_setting_subcategory='enabled' LIMIT 1;" ;
/*
	$sql_settings_auth_type = "INSERT INTO public.v_domain_settings (domain_uuid, domain_setting_uuid, domain_setting_category, domain_setting_subcategory, domain_setting_name, domain_setting_value, domain_setting_order, domain_setting_enabled, domain_setting_description) VALUES('". $account_uuid ."','". new_uuid() ."','provision', 'auth_type', 'text','basic', 0, true, 'added from webhook');";
        $sql_settings_prov_enable = "INSERT INTO public.v_domain_settings (domain_uuid, domain_setting_uuid, domain_setting_category, domain_setting_subcategory, domain_setting_name, domain_setting_value, domain_setting_order, domain_setting_enabled, domain_setting_description) VALUES('". $account_uuid ."','". new_uuid() ."','provision', 'enabled', 'boolean',true, 0, true, 'added from webhook');";
        $sql_settings_httpauth_enable = "INSERT INTO public.v_domain_settings (domain_uuid, domain_setting_uuid, domain_setting_category, domain_setting_subcategory, domain_setting_name, domain_setting_value, domain_setting_order, domain_setting_enabled, domain_setting_description) VALUES('". $account_uuid ."','". new_uuid() ."','provision', 'http_auth_enabled', 'boolean',true, 0, true, 'added from webhook');";
        $sql_settings_httpauth_username = "INSERT INTO public.v_domain_settings (domain_uuid, domain_setting_uuid, domain_setting_category, domain_setting_subcategory, domain_setting_name, domain_setting_value, domain_setting_order, domain_setting_enabled, domain_setting_description) VALUES('". $account_uuid ."','". new_uuid() ."','provision', 'http_auth_username', 'text','". $account_id ."', 0, true, 'added from webhook');";
        $sql_settings_httpauth_password = "INSERT INTO public.v_domain_settings (domain_uuid, domain_setting_uuid, domain_setting_category, domain_setting_subcategory, domain_setting_name, domain_setting_value, domain_setting_order, domain_setting_enabled, domain_setting_description) VALUES('". $account_uuid ."','". new_uuid() ."','provision', 'http_auth_password', 'array','". $other_uuid  ."', 0, true, 'added from webhook');";
        $sql_settings_gs_url_path = "INSERT INTO public.v_domain_settings (domain_uuid, domain_setting_uuid, domain_setting_category, domain_setting_subcategory, domain_setting_name, domain_setting_value, domain_setting_order, domain_setting_enabled, domain_setting_description) VALUES('". $account_uuid ."','". new_uuid() ."','provision', 'grandstream_config_server_path', 'text','". $prov_domain . "/app/provision/', 0, true, 'added from webhook');";
        $sql_settings_gs_pb_url_path = "INSERT INTO public.v_domain_settings (domain_uuid, domain_setting_uuid, domain_setting_category, domain_setting_subcategory, domain_setting_name, domain_setting_value, domain_setting_order, domain_setting_enabled, domain_setting_description) VALUES('". $account_uuid ."','". new_uuid() ."','provision', 'grandstream_phonebook_xml_server_path', 'text','". $prov_domain . "/app/provision/', 0, true, 'added from webhook');";
        $sql_settings_gs_pb_download = "INSERT INTO public.v_domain_settings (domain_uuid, domain_setting_uuid, domain_setting_category, domain_setting_subcategory, domain_setting_name, domain_setting_value, domain_setting_order, domain_setting_enabled, domain_setting_description) VALUES('". $account_uuid ."','". new_uuid() ."','provision', 'grandstream_phonebook_download', 'text','3', 0, true, 'added from webhook');";
        $sql_settings_gs_pb_interval= "INSERT INTO public.v_domain_settings (domain_uuid, domain_setting_uuid, domain_setting_category, domain_setting_subcategory, domain_setting_name, domain_setting_value, domain_setting_order, domain_setting_enabled, domain_setting_description) VALUES('". $account_uuid ."','". new_uuid() ."','provision', 'grandstream_phonebook_interval', 'text','5', 0, true, 'added from webhook');";
        $sql_settings_gs_contact_gs= "INSERT INTO public.v_domain_settings (domain_uuid, domain_setting_uuid, domain_setting_category, domain_setting_subcategory, domain_setting_name, domain_setting_value, domain_setting_order, domain_setting_enabled, domain_setting_description) VALUES('". $account_uuid ."','". new_uuid() ."','provision', 'contact_grandstream', 'boolean','1', 0, true, 'added from webhook');";
         $sql_settings_yealink_provision_url = "INSERT INTO public.v_domain_settings (domain_uuid, domain_setting_uuid, domain_setting_category, domain_setting_subcategory, domain_setting_name, domain_setting_value, domain_setting_order, domain_setting_enabled, domain_setting_description) VALUES('". $account_uuid ."','". new_uuid() ."','provision', 'yealink_provision_url', 'text','". $prov_url ."', 0, true, 'added from webhook');";
        $sql_settings_yealink_trust_ctrl = "INSERT INTO public.v_domain_settings (domain_uuid, domain_setting_uuid, domain_setting_category, domain_setting_subcategory, domain_setting_name, domain_setting_value, domain_setting_order, domain_setting_enabled, domain_setting_description) VALUES('". $account_uuid ."','". new_uuid() ."','provision', 'yealink_trust_ctrl', 'text','0', 0, true, 'added from webhook');";
        $sql_settings_yealink_trust_certs = "INSERT INTO public.v_domain_settings (domain_uuid, domain_setting_uuid, domain_setting_category, domain_setting_subcategory, domain_setting_name, domain_setting_value, domain_setting_order, domain_setting_enabled, domain_setting_description) VALUES('". $account_uuid ."','". new_uuid() ."','provision', 'yealink_trust_certificates', 'text','0', 0, true, 'added from webhook');";
	$sql_settings_remove = "DELETE FROM public.v_domain_settings WHERE domain_uuid='". $account_uuid  ."';";

*/



	if ($json['action'] === 'doc_created' && $json['type'] === 'account'){

// good $sql = "INSERT INTO public.v_domains (domain_uuid, domain_name, domain_enabled, domain_description) VALUES('". $account_uuid ."', '" . $prov_domain  .  "', true , '". $request_data_account['name'] ."');";
       $sql = "INSERT INTO public.v_domains (domain_uuid, domain_name, domain_enabled, domain_description) VALUES($1, $2 , $3 , $4 );";

        $params = [
            $account_uuid ,
            $prov_domain ,
            true ,
            $request_data_account['name']
        ];
        safe_sql_exec($conn_pg, $sql, $params);
        file_put_contents("/var/www/html/webhook-data.log",$params, FILE_APPEND);

	seed_polycom_timezones($conn_pg, $polycom_timezones);
	seed_polycom_languages($conn_pg, $polycom_languages);

	seed_fanvil_timezones($conn_pg, $fanvil_timezones);
	seed_fanvil_languages($conn_pg, $fanvil_languages);
	
	seed_grandstream_timezones($conn_pg, $grandstream_timezones);
	seed_grandstream_languages($conn_pg, $grandstream_languages);

	seed_yealink_timezones($conn_pg, $yealink_timezones);
	seed_yealink_languages($conn_pg, $yealink_languages);

	$fv_tz   = resolve_fanvil_tz_from_db($conn_pg, $request_data_account['timezone'] ?? 'auto', $fanvil_timezones);
$fv_lang = resolve_fanvil_language_from_db($conn_pg, $request_data_account, $fanvil_languages);

upsert_domain_setting_value($conn_pg, $account_uuid, 'provision', 'fanvil_time_zone',   'text', $fv_tz['fv_tz']);
upsert_domain_setting_value($conn_pg, $account_uuid, 'provision', 'fanvil_dst_enable',  'text', $fv_tz['dst_enable']);
upsert_domain_setting_value($conn_pg, $account_uuid, 'provision', 'fanvil_language',    'text', $fv_lang['fv_lang']);


$pc_tz   = resolve_polycom_tz_from_db($conn_pg, $request_data_account['timezone'] ?? 'auto', $polycom_timezones);
$pc_lang = resolve_polycom_language_from_db($conn_pg, $request_data_account, $polycom_languages);

upsert_domain_setting_value($conn_pg, $account_uuid, 'provision', 'polycom_gmt_offset',       'text', $pc_tz['gmt_offset']);
upsert_domain_setting_value($conn_pg, $account_uuid, 'provision', 'polycom_dst_enable',       'text', $pc_tz['dst_enable']);
upsert_domain_setting_value($conn_pg, $account_uuid, 'provision', 'polycom_display_language', 'text', $pc_lang['display_language']);

//	shell_exec("sudo psql -d " . '"' . $dbconn . '" -c ' . '"' . $sql . '"'  );

	} else if ($json['action'] === 'doc_edited'&& $json['type'] === 'account'){
//	$sel_query_acc = "SELECT domain_uuid from public.v_domains WHERE domain_name='". $prov_domain ."';";
        $sel_query_acc = "SELECT domain_uuid from public.v_domains WHERE domain_uuid = $1;";
//	$query_account =  trim(shell_exec("sudo psql -qtAX -d " . '"' . $dbconn . '" -c ' . '"' . $sel_query_acc . '"'  ));
        $query_account =  safe_sql_exec($conn_pg, $sel_query_acc, [$account_uuid]);
	if (pg_num_rows($query_account) == 0) {
	file_put_contents("/var/www/html/webhook-data.log",print_r($sql,true), FILE_APPEND);
//	$sql_ins = "INSERT INTO public.v_domains (domain_uuid, domain_name, domain_enabled, domain_description) VALUES('". $account_uuid ."', '" .  $prov_domain .  "', true , '". $request_data_account['name'] ."');";
        $sql_ins = "INSERT INTO public.v_domains (domain_uuid, domain_name, domain_enabled, domain_description) VALUES($1, $2 , $3 , $4 );";
        safe_sql_exec($conn_pg, $sql_ins, [$account_uuid, $prov_domain,true,$request_data_account['name']]);
	} else {
//	$sql = "UPDATE public.v_domains SET domain_name='" . $prov_domain . "', domain_description='". $request_data_account['name'] ."' WHERE domain_uuid='" . $account_uuid .   "';";
        $sql = "UPDATE public.v_domains SET domain_name = $1, domain_description = $2 WHERE domain_uuid = $3;";
        $sql_params = [
            $prov_domain,
            $request_data_account['name'],
            $account_uuid
        ];

	safe_sql_exec($conn_pg, $sql, $sql_params);
        }

	$fv_tz   = resolve_fanvil_tz_from_db($conn_pg, $request_data_account['timezone'] ?? 'auto', $fanvil_timezones);
$fv_lang = resolve_fanvil_language_from_db($conn_pg, $request_data_account, $fanvil_languages);

upsert_domain_setting_value($conn_pg, $account_uuid, 'provision', 'fanvil_location',   'text', $fv_tz['fv_tz']);
//upsert_domain_setting_value($conn_pg, $account_uuid, 'provision', 'fanvil_time_zone',   'text', $fv_tz['fv_tz']);
upsert_domain_setting_value($conn_pg, $account_uuid, 'provision', 'fanvil_dst_enable',  'text', $fv_tz['dst_enable']);
upsert_domain_setting_value($conn_pg, $account_uuid, 'provision', 'fanvil_language',    'text', $fv_lang['fv_lang']);

$pc_tz   = resolve_polycom_tz_from_db($conn_pg, $request_data_account['timezone'] ?? 'auto', $polycom_timezones);
$pc_lang = resolve_polycom_language_from_db($conn_pg, $request_data_account, $polycom_languages);

upsert_domain_setting_value($conn_pg, $account_uuid, 'provision', 'polycom_gmt_offset',       'text', $pc_tz['gmt_offset']);
upsert_domain_setting_value($conn_pg, $account_uuid, 'provision', 'polycom_dst_enable',       'text', $pc_tz['dst_enable']);
upsert_domain_setting_value($conn_pg, $account_uuid, 'provision', 'polycom_display_language', 'text', $pc_lang['display_language']);

	seed_polycom_timezones($conn_pg, $polycom_timezones);
	seed_polycom_languages($conn_pg, $polycom_languages);

	seed_fanvil_timezones($conn_pg, $fanvil_timezones);
	seed_fanvil_languages($conn_pg, $fanvil_languages);
	seed_grandstream_timezones($conn_pg, $grandstream_timezones);
	seed_grandstream_languages($conn_pg, $grandstream_languages);

	seed_yealink_timezones($conn_pg, $yealink_timezones);
	seed_yealink_languages($conn_pg, $yealink_languages);

	$account_timezone = resolve_account_timezone($request_data_account, 'America/Santo_Domingo');
//upsert_domain_timezone($conn_pg, $account_uuid, $account_timezone);

$account_tz = $request_data_account['timezone'] ?? 'auto';
$tz_value   = resolve_grandstream_tz_from_db($conn_pg, $account_tz, $grandstream_timezones);

// Zona horaria estándar del dominio en FusionPBX
upsert_domain_setting_value(
    $conn_pg,
    $account_uuid,
    'domain',
    'time_zone',
    'name',
    $account_tz,
    'text'
);

// Si además quieres guardar el valor POSIX/Grandstream en una subcategoría propia:
upsert_domain_setting_value(
    $conn_pg,
    $account_uuid,
    'provision',
    'grandstream_time_zone',
    'text',
    $tz_value,
    'text'
);

$yl_tz = resolve_yealink_tz_from_db($conn_pg, $request_data_account['timezone'] ?? 'auto', $yealink_timezones);

upsert_domain_setting_value($conn_pg, $account_uuid, 'provision', 'yealink_time_zone',      'text', $yl_tz['tz_offset']);
//upsert_domain_setting_value($conn_pg, $account_uuid, 'provision', 'yealink_time_zone_name', 'text', $yl_tz['tz_name']);
upsert_domain_setting_value($conn_pg, $account_uuid, 'provision', 'yealink_dst_enable',     'text', $yl_tz['dst_enable']);
upsert_domain_setting_value($conn_pg, $account_uuid, 'provision', 'yealink_dst_type',       'text', $yl_tz['dst_type']);


        
        
// Dentro de provisioner() para cuenta (doc_created / doc_edited):
$gs_lang = resolve_grandstream_language_from_db($conn_pg, $request_data_account, $grandstream_languages);

// Setting para el provisioner / template de Grandstream
upsert_domain_setting_value(
    $conn_pg,
    $account_uuid,
    'provision',
    'grandstream_display_language',
    'text',
    $gs_lang['lang_code']
);

// Si tu plantilla también usa etiqueta de idioma del dominio (opcional):
upsert_domain_setting_value(
    $conn_pg,
    $account_uuid,
    'domain',
    'language',
    'name',
    $gs_lang['fusion_tag']
);

// Dentro de provisioner() para cuenta (doc_created / doc_edited):
$yl_lang = resolve_yealink_language_from_db($conn_pg, $request_data_account, $yealink_languages);

// Setting para el provisioner / template de Yealink
upsert_domain_setting_value(
    $conn_pg,
    $account_uuid,
    'provision',
    'yealink_language_gui',
    'text',
    $yl_lang['yl_lang']
);

// Opcional: mantener sincronizado el tag del dominio si no lo escribió ya Grandstream
upsert_domain_setting_value(
    $conn_pg,
    $account_uuid,
    'domain',
    'language',
    'name',
    $yl_lang['fusion_tag']
);

        
        $res_check = safe_sql_exec($conn_pg, $sql_settings_prov_check, [$account_uuid, 'provision', 'enabled']);
	//file_put_contents("/var/www/html/webhook-data.log",$sql_settings_check, FILE_APPEND);

	if (pg_num_rows($res_check) == 0) {
$sql_insert_setting = "INSERT INTO public.v_domain_settings
    (domain_uuid, domain_setting_uuid, domain_setting_category, domain_setting_subcategory, domain_setting_name, domain_setting_value, domain_setting_order, domain_setting_enabled, domain_setting_description)
    VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9);";

// Agrupamos tus configuraciones en una matriz limpia
$settings_to_insert = [
    ['http_auth_type', 'text', 'basic', 0, 'true'],
    ['enabled', 'boolean', 'true', 0, 'true'],
    ['http_auth_enabled', 'boolean', 'true', 0, 'true'],
    ['http_auth_username', 'text', $account_id, 0, 'true'],
    ['http_auth_password', 'array', $other_uuid, 0, 'true'],
    ['grandstream_config_server_path', 'text', $prov_domain . ":444/" . $account_id . '/' . $other_uuid . '/', 0, 'true'],
    ['grandstream_phonebook_xml_server_path', 'text', $prov_domain . ":444/" . $account_id . '/' . $other_uuid . '/', 0, 'true'],
    ['grandstream_phonebook_download', 'text', '3', 0, 'true'],
    ['grandstream_phonebook_interval', 'text', '5', 0, 'true'],
    ['contact_grandstream', 'boolean', '1', 0, 'true'],
    ['yealink_provision_url', 'text', 'https://' .  $prov_domain . ":444/" . $account_id . '/' . $other_uuid . '/', 0, 'true'],
    ['yealink_trust_ctrl', 'text', '0', 0, 'true'],
    ['yealink_trust_certificates', 'text', '0', 0, 'true']
];

// Recorremos la matriz y ejecutamos con el Helper seguro
foreach ($settings_to_insert as $set) {
    $params = [
        $account_uuid,       // $1
        new_uuid(),          // $2
        'provision',         // $3 (category)
        $set[0],             // $4 (subcategory)
        $set[1],             // $5 (name)
        $set[2],             // $6 (value)
        $set[3],             // $7 (order)
        $set[4],             // $8 (enabled)
        'added from webhook' // $9 (description)
    ];

    safe_sql_exec($conn_pg, $sql_insert_setting, $params);
}

	}

        







        } else if ($json['action'] === 'doc_deleted' && $json['type'] === 'account'){
	$sql = "DELETE from public.v_domains WHERE domain_uuid = $1 ;";
	file_put_contents("/var/www/html/webhook-data.log",print_r($sql,true), FILE_APPEND);
        safe_sql_exec($conn_pg, $sql, [$account_uuid]);

	} else {
		                echo "No action or event from webhook performed";
	        }


$device_uuid = preg_replace("/(\w{8})(\w{4})(\w{4})(\w{4})(\w{12})/i", "$1-$2-$3-$4-$5", $device_id);
$account_couch_id = $request_data_device['pvt_account_id'];
$account_couch_uuid = "(SELECT domain_uuid FROM public.v_domains WHERE domain_name='". $prov_domain ."')";
//$account_couch_uuid = preg_replace("/(\w{8})(\w{4})(\w{4})(\w{4})(\w{12})/i", "$1-$2-$3-$4-$5", $account_couch_id);
$mac_address = $request_data_device['mac_address'];
$alllinesck = array_values(array_keys($request_data_device['provision']['combo_keys'])) ;
$alllinesfk = array_values(array_keys($request_data_device['provision']['feature_keys']))  ;

if(isset($alllinesfk)) {
$countfk = 16;
} else {
$countfk = 16;
}

if(isset($alllinesck)){
$countck =  16;
} else {
$countck =  16;
}

if(isset($alllinesek)){
$countek =  16;
} else {
$countek =  16;
}

if(isset($alllinespk)){
$countpk =  16;
} else {
$countpk =  16;
}

$model = $request_data_device['provision']['endpoint_model'];
$brand =  $request_data_device['provision']['endpoint_brand'];
switch($brand){
    case "avaya":
       $modelup = strtoupper($model);
       break;
    case "snom":
        $modelup = strtoupper($model);
       break;
    default:
        $modelup = $model;
        break;
}


	if ($json['action'] === 'doc_created' && $json['type'] === 'device'){
//	$sql = "INSERT INTO public.v_devices (device_uuid, domain_uuid, device_address, device_label, device_vendor, device_model, device_enabled, device_template, device_username, device_password, device_description) VALUES('" . $device_uuid . "'," . $account_couch_uuid . ",'" . $mac_address  . "','" . $request_data_device['name'] . "','" . $request_data_device['provision']['endpoint_brand'] . "','" . $modelup . "', true ,'" . $request_data_device['provision']['endpoint_brand'] . "/" . $modelup . "','" . $request_data_device['sip']['username'] .  "','"  . $request_data_device['sip']['password'] . "','" . $request_data_device['name'] . "');";
	$sql = "INSERT INTO public.v_devices (device_uuid, domain_uuid, device_address, device_label, device_vendor, device_model, device_enabled, device_template, device_username, device_password, device_description) VALUES($1 , $2 , $3 , $4 , $5, $6, $7, $8, $9, $10, $11);";
        $sql_params = [
            $device_uuid,
            $account_uuid,
            $request_data_device['mac_address'],
            $request_data_device['name'],
            $request_data_device['provision']['endpoint_brand'],
            $modelup,
            'true',
            $brand . '/' . $modelup,
            $request_data_device['sip']['username'],
            $request_data_device['sip']['password'],
            $request_data_device['name']
              ];
        safe_sql_exec($conn_pg,$sql,$sql_params);
//        $sql_line= "INSERT INTO public.v_device_lines (domain_uuid, device_line_uuid, device_uuid, line_number, display_name, user_id, auth_id,password, sip_port, sip_transport, register_expires, enabled,server_address) VALUES(" . $account_couch_uuid . ",'". trim(file_get_contents('/proc/sys/kernel/random/uuid')) . "','" . $device_uuid .  "',1,'" . $request_data_device['name'] . "','" . $request_data_device['sip']['username'] . "','" . $request_data_device['sip']['username'] . "','" . $request_data_device['sip']['password'] . "',5060, 'udp', 300,  true,'" . $sip_domain.  "');";

        $sql_line= "INSERT INTO public.v_device_lines (domain_uuid, device_line_uuid, device_uuid, line_number, label, display_name, user_id, auth_id,password, sip_port, sip_transport, register_expires, enabled, server_address) VALUES($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12, $13, $14);";
        $sql_line_params = [
            $account_uuid ,
            new_uuid() ,
            $device_uuid ,
            '1' ,
            $request_data_device['name'] ,
            $request_data_device['name'] ,
            $request_data_device['sip']['username'] ,
            $request_data_device['sip']['username'] ,
            $request_data_device['sip']['password'],
            '5060',
            'udp',
            '300',
            'true',
            $sip_domain
                ];

//        $sql_line= "INSERT INTO public.v_device_lines (domain_uuid, device_line_uuid, device_uuid, line_number, display_name, user_id, auth_id,password, sip_port, sip_transport, register_expires, enabled,server_address) VALUES($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12);";
//        $sql_line_params = [ $account_uuid, new_uuid() ,  $device_uuid , '1' , $request_data_device['name'] , $request_data_device['sip']['username'] , $request_data_device['sip']['username'] , $request_data_device['sip']['password'], "5060" , 'udp', '300',  true, $sip_domain ];
        safe_sql_exec($conn_pg,$sql_line,$sql_line_params);

//        $sql_line_domain= "UPDATE public.v_device_lines set server_address = '" . $sip_domain . "'  WHERE domain_uuid=". $account_couch_uuid  ." AND device_uuid='". $device_uuid  ."';";
         $sql_line_domain= "UPDATE public.v_device_lines set server_address = $1  WHERE domain_uuid = $2 AND device_uuid =  $3;";

	file_put_contents("/var/www/html/webhook-data.log",$sql, FILE_APPEND);

//	shell_exec("sudo psql -d " . '"' . $dbconn . '" -c ' . '"' . $sql_line_domain . '"'  );
	$res_check = safe_sql_exec($conn_pg, $sql_settings_prov_check, [$account_uuid, 'provision', 'enabled']);
	file_put_contents("/var/www/html/webhook-data.log",$sql_settings_check, FILE_APPEND);

	if (pg_num_rows($res_check) == 0) {
$sql_insert_setting = "INSERT INTO public.v_domain_settings
    (domain_uuid, domain_setting_uuid, domain_setting_category, domain_setting_subcategory, domain_setting_name, domain_setting_value, domain_setting_order, domain_setting_enabled, domain_setting_description)
    VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9);";

// Agrupamos tus configuraciones en una matriz limpia
$settings_to_insert = [
    ['http_auth_type', 'text', 'basic', 0, 'true'],
    ['enabled', 'boolean', 'true', 0, 'true'],
    ['http_auth_enabled', 'boolean', 'true', 0, 'true'],
    ['http_auth_username', 'text', $account_id, 0, 'true'],
    ['http_auth_password', 'array', $other_uuid, 0, 'true'],
    ['grandstream_config_server_path', 'text', $prov_domain . ":444/" . $account_id . '/' . $other_uuid . '/', 0, 'true'],
    ['grandstream_phonebook_xml_server_path', 'text', $prov_domain . ":444/" . $account_id . '/' . $other_uuid . '/', 0, 'true'],
    ['grandstream_phonebook_download', 'text', '3', 0, 'true'],
    ['grandstream_phonebook_interval', 'text', '5', 0, 'true'],
    ['contact_grandstream', 'boolean', '1', 0, 'true'],
    ['yealink_provision_url', 'text', $prov_domain . ":444/" . $account_id . '/' . $other_uuid . '/', 0, 'true'],
    ['yealink_trust_ctrl', 'text', '0', 0, 'true'],
    ['yealink_trust_certificates', 'text', '0', 0, 'true']
];

// Recorremos la matriz y ejecutamos con el Helper seguro
foreach ($settings_to_insert as $set) {
    $params = [
        $account_uuid,       // $1
        new_uuid(),          // $2
        'provision',         // $3 (category)
        $set[0],             // $4 (subcategory)
        $set[1],             // $5 (name)
        $set[2],             // $6 (value)
        $set[3],             // $7 (order)
        $set[4],             // $8 (enabled)
        'added from webhook' // $9 (description)
    ];

    safe_sql_exec($conn_pg, $sql_insert_setting, $params);

}





	}


	} if ($json['action'] === 'doc_deleted' && $json['type'] === 'device'){
	$sql = "DELETE FROM public.v_devices WHERE device_uuid = $1 ;";

	safe_sql_exec($conn_pg, $sql,[$device_uuid]);

	} else if  ($json['action'] === 'doc_edited' && $json['type'] === 'device'){
//	        $sel_query_devices = "SELECT device_uuid FROM public.v_devices WHERE domain_uuid='". $account_uuid ."' AND device_address='". $mac_address ."';";
            $sel_query_devices = "SELECT device_uuid FROM public.v_devices WHERE domain_uuid = $1 AND device_address =  $2 ;";


	        $sel_query_device_line = "SELECT device_line_uuid FROM v_device_lines WHERE device_uuid = $1  AND domain_uuid = $2 AND line_number = $3;";
	        $query_devices =  safe_sql_exec($conn_pg, $sel_query_devices,[$account_uuid, $mac_address]) ;
	        $query_lines =  safe_sql_exec($conn_pg, $sel_query_device_line,[$device_uuid, $account_uuid, 1 ]);
                $query_lines_rows = pg_fetch_assoc($query_lines);
                $query_lines_info = $query_lines_rows['device_line_uuid'];

	        if(pg_num_rows($query_devices) == 0){
//	        $sql_ins = "INSERT INTO public.v_devices (device_uuid, domain_uuid, device_address, device_label, device_vendor, device_model, device_enabled, device_template, device_username, device_password) VALUES('". $device_uuid ."','" . $account_uuid . "','".$mac_address."', '".$request_data_device['name'] ."', '". $request_data_device['provision']['endpoint_brand']  ."','". $modelup ."', true ,'". $request_data_device['provision']['endpoint_brand'] . '/' . $modelup . "', '". $request_data_device['sip']['username'] ."', '" . $request_data_device['sip']['password'] . "') ;";
                $sql_ins = "INSERT INTO public.v_devices (device_uuid, domain_uuid, device_address, device_label, device_vendor, device_model, device_enabled, device_template, device_username, device_password) VALUES($1, $2, $3, $4, $5, $6, $7, $8, $9, $10) ;";
                $params_ins = [
                    $device_uuid ,
                    $account_uuid ,
                    $mac_address ,
                    $request_data_device['name'],
                    $request_data_device['provision']['endpoint_brand'] ,
                    $modelup,
                    true ,
                    $request_data_device['provision']['endpoint_brand'] . '/' . $modelup ,
                    $request_data_device['sip']['username'],
                    $request_data_device['sip']['password']
                        ];
                safe_sql_exec($conn_pg, $sql_ins,$params_ins) ;

//                $sql_line= "INSERT INTO public.v_device_lines (domain_uuid, device_line_uuid, device_uuid, line_number, label, display_name, user_id, auth_id,password, sip_port, sip_transport, register_expires, enabled, server_address) VALUES('" . $account_uuid . "','". trim(file_get_contents('/proc/sys/kernel/random/uuid')) . "','" . $device_uuid .  "','1','" . $request_data_device['name'] . "','" . $request_data_device['name'] . "','" . $request_data_device['sip']['username'] . "','" . $request_data_device['sip']['username'] . "','" . $request_data_device['sip']['password'] . "',5060, 'udp', 300,  true,'". $sip_domain  . "');";
                $sql_line= "INSERT INTO public.v_device_lines (domain_uuid, device_line_uuid, device_uuid, line_number, label, display_name, user_id, auth_id,password, sip_port, sip_transport, register_expires, enabled, server_address) VALUES($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12, $13, $14);";
                $sql_line_params = [ $account_uuid ,
                                     new_uuid() ,
                                     $device_uuid ,
                                     '1' ,
                                     $request_data_device['name'] ,
                                     $request_data_device['name'] ,
                                     $request_data_device['sip']['username'] ,
                                     $request_data_device['sip']['username'] ,
                                     $request_data_device['sip']['password'] ,
                                     '5060',
                                     'udp',
                                     '300',
                                      true,
                                      $sip_domain
                                        ];
                safe_sql_exec($conn_pg, $sql_line ,$sql_line_params);




	        } else if(pg_num_rows($query_devices) !== 0 && pg_num_rows($query_lines) !== 0){
                $user_id = $request_data_device['presence_id'];
	   //    $sql = "UPDATE public.v_devices SET domain_uuid=".$account_uuid.", device_address='".$mac_address."', device_label='".$user_id ."', device_vendor='". $request_data_device['provision']['endpoint_brand'] ."', device_model='".$modelup ."', device_enabled=true, device_template='".$request_data_device['provision']['endpoint_brand'] . "/" . $modelup  ."', device_username='".$request_data_device['sip']['username']."', device_password='".$request_data_device['sip']['password']."' WHERE device_uuid='".$device_uuid ."' AND device_address='". $mac_address . "';";
	 	 $sql = "UPDATE public.v_devices SET domain_uuid = $1 , device_address = $2, device_label = $3, device_vendor = $4, device_model = $5, device_enabled = $6, device_template = $7 , device_username = $8 , device_password = $9 WHERE device_uuid = $10 ;";
                 $sql_params =
                   [ $account_uuid,
                     $mac_address,
                     $user_id ,
                     $request_data_device['provision']['endpoint_brand'] ,
                     $modelup,
                     'true' ,
                     $request_data_device['provision']['endpoint_brand'] . "/" . $modelup ,
                     $request_data_device['sip']['username'],
                     $request_data_device['sip']['password'],
                     $device_uuid
                         ];

                 safe_sql_exec($conn_pg, $sql, $sql_params);


//                 $sql_line_domain= "UPDATE public.v_device_lines set line_number='1',label='". $request_data_device['name'] ."', label='". $user_id ."' , display_name='". $user_id ."',user_id='". $request_data_device['sip']['username']."',auth_id='". $request_data_device['sip']['username'] ."', password='". $request_data_device['sip']['password'] ."', server_address='". $sip_domain . "'  WHERE domain_uuid='". $account_couch_uuid  ."' AND device_uuid='". $device_uuid  ."' WHERE device_uuid='". $device_uuid  . "' AND device_line_uuid='". $query_lines ."';";
                $sql_line_domain= "UPDATE public.v_device_lines set line_number = $1, label = $2 , display_name = $3 , user_id = $4 , auth_id = $5 , password = $6 , server_address = $7  WHERE domain_uuid = $8 AND device_uuid = $9  AND device_line_uuid = $10 ;";
                $sql_line_domain_params = [
                     '1',
                     $request_data_device['name'] ,
                     $request_data_device['name'],
                     $request_data_device['sip']['username'] ,
                     $request_data_device['sip']['username'] ,
                     $request_data_device['sip']['password'],
                     $sip_domain,
                     $account_uuid,
                     $device_uuid,
                     $query_lines_info
                        ];

                 safe_sql_exec($conn_pg, $sql_line_domain, $sql_line_domain_params);
	file_put_contents("/var/www/html/webhook-data.log",print_r($sql_line_domain_params,true), FILE_APPEND);




	        } else {

	        echo "do nothing";

	        }

		$vendor = strtolower(trim((string)$request_data_device['provision']['endpoint_brand']));
$family = trim((string)($request_data_device['provision']['endpoint_family']?: 'default'));
$resolved_vars = [];

if ($vendor === 'yealink') {
    $raw = build_yealink_t2x_volume_vars($request_data_device, $yealink_t2x_volume_profile);

    // Subcategorías limpias para v_device_settings
    $resolved_vars = [
        'yealink_t2x_handfree_spk_vol'  => $raw['voice.handfree.spk_vol'],
        'yealink_t2x_handset_spk_vol'   => $raw['voice.handset.spk_vol'],
        'yealink_t2x_headset_spk_vol'   => $raw['voice.headset.spk_vol'],
        'yealink_t2x_handfree_tone_vol' => $raw['voice.handfree.tone_vol'],
        'yealink_t2x_handset_tone_vol'  => $raw['voice.handset.tone_vol'],
        'yealink_t2x_headset_tone_vol'  => $raw['voice.headset.tone_vol'],
    ];
} elseif ($vendor === 'polycom') {
    $resolved_vars = build_polycom_volume_vars($request_data_device, $polycom_volume_profiles, $family);

} elseif ($vendor === 'grandstream') {
   	$resolved_vars = build_grandstream_volume_vars($request_data_device, $grandstream_volume_profiles, $family);
}

if (!empty($resolved_vars) && $device_uuid !== '' && $account_uuid !== '') {
    sync_device_volumes_to_fusionpbx(
        $conn_pg,
        $device_uuid,
        $account_uuid,
        $vendor,
        $resolved_vars,
        $actor_user_uuid ?? null
    );
 }


               // $sql_lines_ck_del= "DELETE FROM public.v_device_keys WHERE device_uuid=(SELECT device_uuid FROM public.v_devices WHERE device_address='". $request_data_device['mac_address']."') ;" ;
               $sql_lines_ck_del= "DELETE FROM public.v_device_keys WHERE device_uuid = $1 ;" ;
               safe_sql_exec($conn_pg, $sql_lines_ck_del,[$device_uuid]);

	        //shell_exec("sudo psql -d " . '"' . $dbconn . '" -c ' . '"' . $sql_lines_ck_del . '"'  );


                $key_none_ck = range(0,($countck - 1));
                $vendor_uuid_query = "SELECT device_vendor_uuid from v_device_vendors where name = $1;";
                $vendor_query = safe_sql_exec($conn_pg, $vendor_uuid_query,[ $request_data_device['provision']['endpoint_brand'] ]);
                $vendor_row = pg_fetch_assoc($vendor_query);
                $vendor_uuid = $vendor_row['device_vendor_uuid'];

   //              file_put_contents("/var/www/html/webhook-data.log",print_r($vendor_row,true), FILE_APPEND);


	        $sel_query = "SELECT value FROM public.v_device_vendor_functions where device_vendor_uuid = $1 and type = $2;";
                $none_sql = safe_sql_exec($conn_pg, $sel_query,[ $vendor_uuid , 'none' ]);
                $none_row = pg_fetch_assoc($none_sql);
                $none = $none_row['value'];

                $call_park_sql = safe_sql_exec($conn_pg, $sel_query,[ $vendor_uuid , 'monitored call park' ]);
                $call_park_row = pg_fetch_assoc($call_park_sql);
                $call_park = $call_park_row['value'];

                $presence_sql = safe_sql_exec($conn_pg, $sel_query,[ $vendor_uuid , 'blf' ]);
                $presence_row = pg_fetch_assoc($presence_sql);
                $presence = $presence_row['value'];

                $speed_dial_sql = safe_sql_exec($conn_pg, $sel_query,[ $vendor_uuid , 'speed dial' ]);
                $speed_dial_row = pg_fetch_assoc($speed_dial_sql);
                $speed_dial = $speed_dial_row['value'];

                $lineline_sql = safe_sql_exec($conn_pg, $sel_query,[ $vendor_uuid , 'line' ]);
                $lineline_row = pg_fetch_assoc($lineline_sql);
                $lineline = $lineline_row['value'];

                $transfer_sql = safe_sql_exec($conn_pg, $sel_query,[ $vendor_uuid , 'transfer' ]);
                $transfer_row = pg_fetch_assoc($transfer_sql);
                $transfer = $transfer_row['value'];

                $call_return_sql = safe_sql_exec($conn_pg, $sel_query,[ $vendor_uuid , 'call_return' ]);
                $call_return_row = pg_fetch_assoc($call_return_sql);
                $call_return = $call_return_row['value'];

                $map_key_type = ["none" => $none , "personal parking" => $call_park, 'parking' => $call_park , 'presence' => $presence , 'speed_dial' => $speed_dial , 'speed dial' => $speed_dial , 'line' => $lineline, 'transfer' => $transfer , 'call_return' => $call_return, "" => $none, null => $none ];








                // 1. Conseguir el UUID real del dispositivo antes del bucle para no sobrecargar la BD
                    $sql_get_dev = "SELECT device_uuid FROM public.v_devices WHERE device_address = $1 LIMIT 1;";
                    $res_dev = safe_sql_exec($conn_pg, $sql_get_dev, [$request_data_device['mac_address']]);
                    $dev_row = pg_fetch_assoc($res_dev);
                    $real_device_uuid = $dev_row ? $dev_row['device_uuid'] : $device_uuid;
                    // $real_device_uuid = $trim($device_uuid);
                    $device_key_line_ck = '0';

                    // 2. Definir el query genérico con marcadores de posición
                    $sql_insert_key = "INSERT INTO public.v_device_keys
                        (domain_uuid, device_key_uuid, device_uuid, device_key_id, device_key_category, device_key_vendor, device_key_type, device_key_subtype, device_key_line, device_key_value, device_key_extension, device_key_label)
                        VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12);";

                    for ($h = 0; $h < $countfk; $h++) {
                        // Obtenemos los valores limpios correspondientes a esta iteración...
                        $params_key_line = [
                            $account_uuid,                     // $1
                            new_uuid(),                        // $2 (En lugar de leer /proc/sys/... en cada vuelta, usa tu función)
                            $device_uuid,                 // $3
                            $h,                                // $4
                            'line',                            // $5 (O la categoría que corresponda: memory, expansion, etc.)
                            $request_data_device['provision']['endpoint_brand'], // $6
                            $map_key_type['none'] ,                             // $7
                            '',                                // $8
                            $device_key_line_ck,               // $9
                            '',                                // $10
                            '',                                // $11
                            ''                                 // $12
                        ];
                         $params_key_memory = [
                            $account_uuid,                     // $1
                            new_uuid(),                        // $2 (En lugar de leer /proc/sys/... en cada vuelta, usa tu función)
                            $device_uuid,                 // $3
                            $h,                                // $4
                            'memory',                            // $5 (O la categoría que corresponda: memory, expansion, etc.)
                            $request_data_device['provision']['endpoint_brand'], // $6
                            $map_key_type['none'] ,                             // $7
                            '',                                // $8
                            $device_key_line_ck,               // $9
                            '',                                // $10
                            '',                                // $11
                            ''                                 // $12
                        ];
                          $params_key_expansion = [
                            $account_uuid,                     // $1
                            new_uuid(),                        // $2 (En lugar de leer /proc/sys/... en cada vuelta, usa tu función)
                            $device_uuid,                 // $3
                            $h,                                // $4
                            'expansion',                            // $5 (O la categoría que corresponda: memory, expansion, etc.)
                            $request_data_device['provision']['endpoint_brand'], // $6
                            $map_key_type['none'] ,                             // $7
                            '',                                // $8
                            $device_key_line_ck,               // $9
                            '',                                // $10
                            '',                                // $11
                            ''                                 // $12
                        ];
                           $params_key_progr = [
                            $account_uuid,                     // $1
                            new_uuid(),                        // $2 (En lugar de leer /proc/sys/... en cada vuelta, usa tu función)
                            $device_uuid,                 // $3
                            $h,                                // $4
                            'programmable',                            // $5 (O la categoría que corresponda: memory, expansion, etc.)
                            $request_data_device['provision']['endpoint_brand'], // $6
                            $map_key_type['none'] ,                             // $7
                            '',                                // $8
                            $device_key_line_ck,               // $9
                            '',                                // $10
                            '',                                // $11
                            ''                                 // $12
                        ];
                        // Se ejecuta de manera nativa e inmediata mediante memoria
                        safe_sql_exec($conn_pg, $sql_insert_key, $params_key_line);
                        safe_sql_exec($conn_pg, $sql_insert_key, $params_key_memory);
                        safe_sql_exec($conn_pg, $sql_insert_key, $params_key_expansion);
             //           safe_sql_exec($conn_pg, $sql_insert_key, $params_progr);
                    }

                $sql_lines_ck = "UPDATE public.v_device_keys SET domain_uuid = $1, device_uuid = $2, device_key_vendor = $3, device_key_type = $4 , device_key_line = $5, device_key_value = $6, device_key_label = $7 WHERE device_uuid = $8  and  device_key_category = $9 and device_key_type = $10 and device_key_id = $11 ;";


                for($i = 0 ; $i <= $countck ; $i++ ){

              //  $sql_lines_ck[$i] = "UPDATE public.v_device_keys SET domain_uuid = $1, device_uuid = $2, device_key_vendor = $3, device_key_type = $4 , device_key_line = $5, device_key_value = $6, device_key_label = $7 WHERE device_uuid = $8  and  device_key_category = $9 and device_key_type = $10 and device_key_id = $11 ;";
          //      $sql_lines_ck[$i] = "UPDATE public.v_device_keys SET domain_uuid = '".$account_uuid."', device_uuid = '".$device_uuid ."', device_key_vendor = '". $request_data_device['provision']['endpoint_brand'] ."', device_key_type = '".$map_key_type[$device_key_type_ck] ."' , device_key_line = '0', device_key_value = '". $device_key_value_ck."', device_key_label = '" .$device_key_label_ck ."' WHERE device_uuid = '".$device_uuid ."'  and  device_key_category = 'line' and device_key_type = '".  $none ."' and device_key_id = '". $i ."' ;";
                $device_key_id_ck[$i] = $alllinesck[$i] + 1 ;
                $device_key_value_ck = trim($request_data_device['provision']['combo_keys'][$alllinesck[$i]]['value']['value'])  ;
                $device_key_label_ck = trim($request_data_device['provision']['combo_keys'][$alllinesck[$i]]['value']['label']);
                $device_key_type_ck = str_replace('_',' ',$request_data_device['provision']['combo_keys'][$alllinesck[$i]]['type']) ;

                if($device_key_type_ck === 'parking'){
                    $device_key_value_ck = '*3' . $device_key_value_ck ;
                } else if($device_key_type_ck === 'personal parking'){
                    $user_id = $request_data_device['presence_id'];
//                   $device_key_value_ck = '*3' . $user_id ;
                   $device_key_value_ck = $device_key_value_ck ;

                } else if($device_key_type_ck === 'presence'){
                    $user_id = $request_data_device['presence_id'];
//                    $device_key_value_ck = $user_id ;
                   $device_key_value_ck = $device_key_value_ck ;
                } else {
                    $device_key_value_ck = $device_key_value_ck ;
                }

                $params_key = [
                            $account_uuid,                     // $1
                            $device_uuid,                        // $2 (En lugar de leer /proc/sys/... en cada vuelta, usa tu función)
                            $request_data_device['provision']['endpoint_brand'],                 // $3
                            $map_key_type[$device_key_type_ck],                                // $4
                            '0',                            // $5 (O la categoría que corresponda: memory, expansion, etc.)
                            $device_key_value_ck , // $6
                            $device_key_label_ck ,
                            $device_uuid ,
                            'line',
                            $none,
                            $device_key_id_ck[$i]
                    // $12
                        ];
                                        //file_put_contents("/var/www/html/webhook-data.log",print_r($sql_lines_ck[$i],true), FILE_APPEND);
                                        file_put_contents("/var/www/html/webhook-data.log",print_r($params_key,true), FILE_APPEND);

                safe_sql_exec($conn_pg, $sql_lines_ck, $params_key);

           //     $sql_lines_ck[$i] = "UPDATE public.v_device_keys SET domain_uuid=".$account_couch_uuid.", device_uuid=(SELECT device_uuid from public.v_devices WHERE device_address='".$request_data_device['mac_address']."'), device_key_vendor='".$request_data_device['provision']['endpoint_brand']."', device_key_type='".$call_park."' , device_key_line='".$device_key_line_ck."', device_key_value='*3".$user_id."', device_key_label='".$device_key_label_ck."' WHERE device_uuid='".$device_uuid."'  and  device_key_category='line' and device_key_type='".$none."' and device_key_id='".$device_key_id_ck."' ;";



                }



	        $key_none_fk = range(0,($countfk - 1));


	//    $sql_lines_fk = "UPDATE public.v_device_keys SET domain_uuid = $1, device_uuid = $2, device_key_vendor = $3, device_key_type = $4 , device_key_line = $5, device_key_value = $6, device_key_label = $7 WHERE device_uuid = $8  and  device_key_category = $9 and device_key_type = $10 and device_key_id = $11 ;";

	        for ($j = 0 ; $j < $countfk  ; $j++){

                $sql_lines_fk[$j] = "UPDATE public.v_device_keys SET domain_uuid = $1, device_uuid = $2, device_key_vendor = $3, device_key_type = $4 , device_key_line = $5, device_key_value = $6, device_key_label = $7 WHERE device_uuid = $8  and  device_key_category = $9 and device_key_type = $10 and device_key_id = $11 ;";

                $device_key_type_fk = str_replace('_',' ',$request_data_device['provision']['feature_keys'][$alllinesfk[$j]]['type']) ?? 'none' ;

                $device_key_value_fk = trim($request_data_device['provision']['feature_keys'][$alllinesfk[$j]]['value'])  ;

                $device_key_line_fk = '0';

	        $device_key_id_fk[$j] = $alllinesfk[$j] +1;
	        $device_key_id_none_fk = $key_none_fk[$j];


                if($device_key_type_fk === 'parking'){
                    $device_key_value_fk = '*3' . $device_key_value_fk ;
                } else if ($device_key_type_fk === 'personal parking') {
                    $user_id = $request_data_device['presence_id'];
                   // $device_key_value_fk = '*3' . $user_id ;
                    $device_key_value_fk =  $device_key_value_fk ;
                } else if($device_key_type_fk === 'presence'){
                    $user_id = $request_data_device['presence_id'];
                    //$device_key_value_fk = $user_id ;
                    $device_key_value_fk =  $device_key_value_fk ;
                } else {
                    $device_key_value_fk = $device_key_value_fk ;
                }

                $params_key = [
                            $account_uuid,                     // $1
                            $device_uuid,                        // $2 (En lugar de leer /proc/sys/... en cada vuelta, usa tu función)
                            $request_data_device['provision']['endpoint_brand'],                 // $3
                            $map_key_type[$device_key_type_fk],                                // $4
                            '0',                            // $5 (O la categoría que corresponda: memory, expansion, etc.)
                            $device_key_value_fk , // $6
                            $device_key_label_fk ,
                            $device_uuid ,
                            'memory',
                            $none,
                            $device_key_id_fk[$j]
                    // $12
                        ];
                 safe_sql_exec($conn_pg, $sql_lines_fk[$j], $params_key);


                }
	        $key_none_ek = range(0,($countfk - 1));

        //        $sql_lines_ek = "UPDATE public.v_device_keys SET domain_uuid = $1, device_uuid = $2, device_key_vendor = $3, device_key_type = $4 , device_key_line = $5, device_key_value = $6, device_key_label = $7 WHERE device_uuid = $8  and  device_key_category = $9 and device_key_type = $10 and device_key_id = $11 ;";

	        for($k = 0 ; $k < $countek ; $k++ ){
                  $sql_lines_ek[$k] = "UPDATE public.v_device_keys SET domain_uuid = $1, device_uuid = $2, device_key_vendor = $3, device_key_type = $4 , device_key_line = $5, device_key_value = $6, device_key_label = $7 WHERE device_uuid = $8  and  device_key_category = $9 and device_key_type = $10 and device_key_id = $11 ;";
                 $device_key_type_ek = str_replace('_',' ',$request_data_device['provision']['combo_keys'][$alllinesek[$k]]['type']) ;


                $device_key_value_ek = trim($request_data_device['provision']['combo_keys'][$alllinesck[$k]]['value']['value'])  ;

                $device_key_label_ek = trim($request_data_device['provision']['combo_keys'][$alllinesck[$k]]['value']['label']);

                $device_key_line_ek = '0';

	        $device_key_id_ek = $alllinesek[$k] +1;
	        $device_key_id_none_ek = $key_none_ek[$k];

                 if($device_key_type_ek === 'parking'){
                    $device_key_value_ek = '*3' . $device_key_value_ek ;

                } else if ($device_key_type_ek === 'personal parking') {
                    $user_id = $request_data_device['presence_id'];
                    $device_key_value_ek = '*3' . $user_id ;
                } else if($device_key_type_ek === 'presence'){
                    $user_id = $request_data_device['presence_id'];
                    $device_key_value_ek = $user_id ;
                } else {
                    $device_key_value_ek = $device_key_value_ek ;
                }

                $params_key = [
                            $account_uuid,                     // $1
                            $device_uuid,                        // $2 (En lugar de leer /proc/sys/... en cada vuelta, usa tu función)
                            $request_data_device['provision']['endpoint_brand'],                 // $3
                            $map_key_type[$device_key_type_ek],                                // $4
                            '0',                            // $5 (O la categoría que corresponda: memory, expansion, etc.)
                            $device_key_value_ek , // $6
                            $device_key_label_ek ,
                            $device_uuid ,
                            'expansion',
                            $none,
                            $device_key_id_ek
                    // $12
                        ];
                }


	        } else {
		                echo "No action or event from webhook performed";

	        }

}


function new_uuid(){


$new_uuid = trim(file_get_contents('/proc/sys/kernel/random/uuid'));

return $new_uuid ;

}

function safe_sql_exec($conn, $sql, $params = []) {

    $random_suffix = bin2hex(random_bytes(8));

    static $prepared_sentences = [];

    // Generamos un nombre único para la sentencia preparada basado en el contenido del query
    $query_name = "q_" . $random_suffix;;

    // Verificamos si ya se preparó previamente en esta ejecución para evitar errores de duplicidad
    if (!@pg_prepare($conn, $query_name, $sql)) {
        // Si ya existe o falla la preparación básica, intentamos ejecutar directamente o capturar el error
        $prepared = @pg_prepare($conn, $query_name, $sql);
        if (!$prepared) {
            // Si falla la preparación (y no es porque ya existía), registramos el error
            file_put_contents("/var/www/html/webhook-data.log", "Error al PREPARAR Query: " . pg_last_error($conn) . " | SQL: " . $sql . "\n", FILE_APPEND);
            return false;
        }
        $sentencias_preparadas[$query_name] = true;
    }

    $result = pg_execute($conn, $query_name, $params);

    if (!$result) {
        file_put_contents("/var/www/html/webhook-data.log", "Error in Query: " . pg_last_error($conn) . " | SQL: " . $sql . "\n", FILE_APPEND);
        return false;
    }

    return $result;
}
