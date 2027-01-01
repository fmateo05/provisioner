<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/*
  if ($method !== 'GET' || !preg_match('#^/api/devices/([a-f0-9-]{32,36})$#i', $path, $m)) {
  http_response_code(404);
  echo json_encode(['status' => 'error', 'message' => 'Endpoint not found']);
  exit;
  }

  $deviceUuid = $m[1];
  $domainUuid = $_GET['domain_uuid'] ?? null;
 */

$dsn = sprintf(
        'pgsql:host=%s;port=%s;dbname=%s',
        getenv('FUSION_PG_HOST') ?: 'prov-fusion.lxd',
        getenv('FUSION_PG_PORT') ?: '5432',
        getenv('FUSION_PG_DB') ?: 'fusionpbx'
);
$user = getenv('FUSION_PG_USER') ?: 'fusionpbx';
$pass = getenv('FUSION_PG_PASS') ?: 'f55QjnP9RCdFxD7fHx5r8kBZ0';

$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
/*
  try {

  $sql = 'SELECT device_uuid, domain_uuid, device_address, device_vendor, device_template, device_enabled, device_description
  FROM public.v_devices
  WHERE device_uuid = :device_uuid';
  $params = [':device_uuid' => $deviceUuid];

  if ($domainUuid) {
  $sql .= ' AND domain_uuid = :domain_uuid';
  $params[':domain_uuid'] = $domainUuid;
  }

  $stmt = $pdo->prepare($sql . ' LIMIT 1');
  $stmt->execute($params);
  $device = $stmt->fetch(PDO::FETCH_ASSOC);

  if (!$device) {
  http_response_code(404);
  echo json_encode(['status' => 'error', 'message' => 'Device not found']);
  exit;
  }

  $stmtSettings = $pdo->prepare(
  'SELECT device_setting_uuid, device_setting_category, device_setting_subcategory, device_setting_name, device_setting_value, device_setting_enabled
  FROM public.v_device_settings
  WHERE device_uuid = :device_uuid'
  );
  $stmtSettings->execute([':device_uuid' => $deviceUuid]);
  $settings = $stmtSettings->fetchAll(PDO::FETCH_ASSOC);

  echo json_encode([
  'status' => 'success',
  'data'   => [
  'id'           => $device['device_uuid'],
  'domain_uuid'  => $device['domain_uuid'],
  'mac_address'  => $device['device_address'],
  'vendor'       => $device['device_vendor'],
  'template'     => $device['device_template'],
  'enabled'      => (bool)$device['device_enabled'],
  'description'  => $device['device_description'],
  'settings'     => $settings,
  ],
  ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  } catch (Throwable $e) {
  error_log('[phoneprov-api] ' . $e->getMessage());
  http_response_code(500);
  echo json_encode(['status' => 'error', 'message' => 'Database error']);
  }
 */

function get_pg_connection(): PgSql\Connection {
    static $conn = null;

    if ($conn !== null) {
        return $conn;
    }

    $host     = getenv('PGHOST') ?: 'prov-fusion';
    $port     = getenv('PGPORT') ?: '5432';
    $dbname   = getenv('PGDATABASE') ?: 'fusionpbx';
    $user     = getenv('PGUSER') ?: 'fusionpbx';
    $password = getenv('PGPASSWORD') ?: 'f55QjnP9RCdFxD7fHx5r8kBZ0';
    $sslmode  = getenv('PGSSLMODE') ?: 'prefer';

    // Escapa valores por si contienen espacios o caracteres especiales
    $parts = [
        'host='     . pg_escape_string($host),
        'port='     . (int)$port,
        'dbname='   . pg_escape_string($dbname),
        'user='     . pg_escape_string($user),
        'password=' . pg_escape_string($password),
        'sslmode='  . pg_escape_string($sslmode),
        "options='-c search_path=public -c client_encoding=UTF8'",
    ];

    $conn = pg_connect(implode(' ', $parts));
    if ($conn === false) {
        throw new RuntimeException('No se pudo conectar a PostgreSQL con pg_connect().');
    }

    return $conn;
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
           
            return false;
        }
        $sentencias_preparadas[$query_name] = true;
    }

    $result = pg_execute($conn, $query_name, $params);

    if (!$result) {
       // file_put_contents("/var/www/html/webhook-data.log", "Error in Query: " . pg_last_error($conn) . " | SQL: " . $sql . "\n", FILE_APPEND);
        return false;
    }

    return $result;
}


function get_vendor_key_type_pgsql($conn_pg, string $vendor_uuid, ?string $key_type): string {
    static $cache = [];

    if (!isset($cache[$vendor_uuid])) {
        $sel_query = 'SELECT value FROM public.v_device_vendor_functions WHERE device_vendor_uuid = $1 AND type = $2;';

        $fetch_val = static function (string $type) use ($conn_pg, $vendor_uuid, $sel_query): string {
            $res = safe_sql_exec($conn_pg, $sel_query, [$vendor_uuid, $type]);
            if ($res === false) {
                return '';
            }
            $row = pg_fetch_assoc($res);
            pg_free_result($res);

            return isset($row['value']) ? trim((string)$row['value']) : '';
        };

        $none       = $fetch_val('none');
        $call_park  = $fetch_val('monitored_call_park');
        $presence   = $fetch_val('blf');
        $speed_dial = $fetch_val('speed_dial');
        $line       = $fetch_val('line');
        $transfer   = $fetch_val('transfer');
        $call_return = $fetch_val('call_return');

        $cache[$vendor_uuid] = [
            'none'             => $none,
            'personal_parking' => $call_park !== '' ? $call_park : $none,
            'call_park' => $call_park !== '' ? $call_park : $none,
            'parking'          => $call_park !== '' ? $call_park : $none,
            'presence'         => $presence !== '' ? $presence : $none,
            'blf'              => $presence !== '' ? $presence : $none,
            'speed_dial'       => $speed_dial !== '' ? $speed_dial : $none,
            'speed dial'       => $speed_dial !== '' ? $speed_dial : $none,
            'line'             => $line !== '' ? $line : $none,
            'transfer'         => $transfer !== '' ? $transfer : $none,
            'call_return'      => $call_return !== '' ? $call_return : $none,
            ''                 => $none,
        ];
    }

    $map = $cache[$vendor_uuid];
    $normalized = $key_type === null ? '' : strtolower(trim($key_type));

    if (array_key_exists($normalized, $map) && $map[$normalized] !== '') {
        return $map[$normalized];
    }

    // Si llega un tipo no contemplado en el mapa, conserva el original o el fallback de "none"
    return $normalized !== '' ? $normalized : ($map['none'] ?? '');
}


function get_vendor_key_type_maps_pdo(PDO $pdo, string $vendorUuid): array {
    static $cache = [];

    if (isset($cache[$vendorUuid])) {
        return $cache[$vendorUuid];
    }

    $sql = 'SELECT LOWER(TRIM(type)) AS type, TRIM(value) AS value
            FROM public.v_device_vendor_functions
            WHERE device_vendor_uuid = :vendor_uuid';

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':vendor_uuid' => $vendorUuid]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $byType = [];
    foreach ($rows as $row) {
        $t = strtolower(trim((string)($row['type'] ?? '')));
        $v = trim((string)($row['value'] ?? ''));
        if ($t !== '' && $v !== '') {
            $byType[$t] = $v;
        }
    }

    $none       = $byType['none'] ?? '';
    $callPark   = $byType['monitored_call_park'] ?? ($byType['call_park'] ?? $none);
    $presence   = $byType['blf'] ?? $none;
    $speedDial  = $byType['speed_dial'] ?? ($byType['speed_dial'] ?? $none);
    $line       = $byType['line'] ?? $none;
    $transfer   = $byType['transfer'] ?? $none;
    $callReturn = $byType['call_return'] ?? $none;

    $kazooToFusion = [
        'none'             => $none,
        ''                 => $none,
        'personal parking' => $callPark,
        'parking'          => $callPark,
        'call_park'        => $callPark,
        'presence'         => $presence,
        'blf'              => $presence,
        'speed_dial'       => $speedDial,
        'speed dial'       => $speedDial,
        'line'             => $line,
        'transfer'         => $transfer,
        'call_return'      => $callReturn,
    ];

    $fusionToKazoo = [];
    foreach ($kazooToFusion as $kazooType => $fusionVal) {
        if ($kazooType === '' || $fusionVal === '') {
            continue;
        }
        $k = strtolower($fusionVal);
        if (!isset($fusionToKazoo[$k])) {
            $fusionToKazoo[$k] = match ($kazooType) {
                'personal parking', 'parking', 'call_park' => 'monitored_call_park',
                'presence'                                 => 'blf',
                'speed dial'                               => 'speed_dial',
                default                                    => $kazooType,
            };
        }
    }

    return $cache[$vendorUuid] = [
        'kazoo_to_fusion' => $kazooToFusion,
        'fusion_to_kazoo' => $fusionToKazoo,
        'raw_by_type'     => $byType,
    ];
}

function map_fusion_key_type_to_kazoo_pdo(
	?string $rawType,
	?string $rawCategory,
	array $fusionToKazoo = []
): string {
	$t = strtolower(trim((string)($rawType ?? '')));
	$c = strtolower(trim((string)($rawCategory ?? '')));

	if ($t !== '' && isset($fusionToKazoo[$t])) {
		return $fusionToKazoo[$t];
	}
	if ($c !== '' && isset($fusionToKazoo[$c])) {
		return $fusionToKazoo[$c];
	}

	return match ($t !== '' ? $t : $c) {
		'blf', 'presence', 'automata' => 'blf',
		'speed_dial', 'speeddial'     => 'speed_dial',
		'park', 'call_park'           => 'park',
		'line'                        => 'line',
		'transfer'                    => 'transfer',
		'call_return'                 => 'call_return',
		default                       => ($c !== '' ? $c : 'line'),
	};
}

/**
 * Consulta las funciones del vendor en PostgreSQL y devuelve un mapa
 * [valor_en_bd_en_minusculas => type_en_letra] (ej. "15" => "line", "16" => "speed_dial").
 */
function load_vendor_key_type_map_pdo(PDO $pdo, ?string $vendorUuid, ?string $vendorName = null): array {
	static $cache = [];

	$cacheKey = strtolower(trim((string)($vendorUuid ?: $vendorName ?: '')));
	if ($cacheKey === '') {
		return [];
	}

	if (isset($cache[$cacheKey])) {
		return $cache[$cacheKey];
	}

	$rows = [];

	if ($vendorUuid !== null && trim($vendorUuid) !== '') {
		$stmt = $pdo->prepare(
			'SELECT LOWER(TRIM(type)) AS type, LOWER(TRIM(value)) AS value
			 FROM public.v_device_vendor_functions
			 WHERE device_vendor_uuid = :vendor_uuid'
		);
		$stmt->execute([':vendor_uuid' => trim($vendorUuid)]);
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
	} elseif ($vendorName !== null && trim($vendorName) !== '') {
		$stmt = $pdo->prepare(
			'SELECT LOWER(TRIM(f.type)) AS type, LOWER(TRIM(f.value)) AS value
			 FROM public.v_device_vendor_functions f
			 INNER JOIN public.v_device_vendors v
			         ON v.device_vendor_uuid = f.device_vendor_uuid
			 WHERE LOWER(TRIM(v.name)) = :vendor_name'
		);
		$stmt->execute([':vendor_name' => strtolower(trim($vendorName))]);
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
	}

	$map = [];
	foreach ($rows as $row) {
		$rawType  = (string)($row['type'] ?? '');
		$rawValue = (string)($row['value'] ?? '');
		if ($rawType === '' || $rawValue === '') {
			continue;
		}

		// Normaliza el nombre de función a clave/texto consistente para combo_keys
		$labelType = match (preg_replace('/\s+/', '_', $rawType) ?? $rawType) {
			'monitored_call_park', 'call_park', 'parking', 'personal_parking' => 'call_park',
                        'monitored_call_park', 'call_park', 'parking', 'personal_parking' => 'monitored_call_park',
			'speed_dial', 'speeddial'                                         => 'speed_dial',
			'presence', 'automata'                                            => 'blf',
			default                                                           => preg_replace('/\s+/', '_', $rawType) ?? $rawType,
		};

		// Mapea tanto el código/valor de BD (ej. "16") como el propio type si ya viene en texto
		$map[$rawValue] = $labelType;
		$map[$rawType]  = $labelType;
	}

	return $cache[$cacheKey] = $map;
}

function resolve_vendor_key_function_value_pdo(
	PDO $pdo,
	string $keyType,
	?string $vendorUuid = null,
	?string $vendorName = null,
	?string $fallback = null
): string {
	static $cache = [];

	$normalized = strtolower(trim($keyType));
	$normalized = preg_replace('/[\s\-]+/', '_', $normalized) ?? $normalized;

	if ($normalized === '') {
		return $fallback ?? '';
	}

	// Si ya viene un código numérico explícito, respétalo
	if (ctype_digit($normalized)) {
		return $normalized;
	}

	$vendorKey = strtolower(trim((string)($vendorUuid ?: $vendorName ?: 'default')));
	$cacheKey  = $vendorKey . '|' . $normalized;

	if (array_key_exists($cacheKey, $cache)) {
		return $cache[$cacheKey];
	}

	// Candidatos de nombres en v_device_vendor_functions (incluye alias)
	$aliases = match ($normalized) {
		'park', 'call_park', 'monitored_call_park' => ['call_park', 'park', 'monitored_call_park', 'call park'],
		'speed_dial', 'speeddial'                => ['speed_dial', 'speeddial', 'speed dial'],
		'blf', 'presence', 'automata'            => ['blf', 'presence', 'automata'],
		'line'                                   => ['line'],
		default                                  => [$normalized, str_replace('_', ' ', $normalized)],
	};

	$rows = [];
	if ($vendorUuid !== null && trim($vendorUuid) !== '') {
		$stmt = $pdo->prepare(
			'SELECT LOWER(TRIM(type)) AS type, TRIM(value) AS value
			 FROM public.v_device_vendor_functions
			 WHERE device_vendor_uuid = :vendor_uuid'
		);
		$stmt->execute([':vendor_uuid' => trim($vendorUuid)]);
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
	} elseif ($vendorName !== null && trim($vendorName) !== '') {
		$stmt = $pdo->prepare(
			'SELECT LOWER(TRIM(f.type)) AS type, TRIM(f.value) AS value
			 FROM public.v_device_vendor_functions f
			 INNER JOIN public.v_device_vendors v
			         ON v.device_vendor_uuid = f.device_vendor_uuid
			 WHERE LOWER(TRIM(v.name)) = :vendor_name'
		);
		$stmt->execute([':vendor_name' => strtolower(trim($vendorName))]);
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
	}

	$byType = [];
	foreach ($rows as $row) {
		$t = (string)($row['type'] ?? '');
		$v = trim((string)($row['value'] ?? ''));
		if ($t !== '' && $v !== '' && !isset($byType[$t])) {
			$byType[$t] = $v;
		}
	}

	foreach ($aliases as $candidate) {
		$c = strtolower(trim($candidate));
		if (isset($byType[$c])) {
			return $cache[$cacheKey] = $byType[$c];
		}
	}

	return $cache[$cacheKey] = ($fallback ?? $normalized);
}

/**
 * Resuelve el type en letra para una fila de v_device_keys usando el mapa del vendor.
 */
function resolve_combo_key_type_label(
	PDO $pdo,
	array $row,
	?string $vendorUuid = null,
	?string $vendorName = null
): string {
	$map = load_vendor_key_type_map_pdo($pdo, $vendorUuid, $vendorName);

	$candidates = [
		strtolower(trim((string)($row['device_key_type'] ?? ''))),
		strtolower(trim((string)($row['device_key_category'] ?? ''))),
	];

	foreach ($candidates as $candidate) {
		if ($candidate === '') {
			continue;
		}
		if (isset($map[$candidate])) {
			return $map[$candidate];
		}
		if (!ctype_digit($candidate)) {
			return preg_replace('/\s+/', '_', $candidate) ?? $candidate;
		}
	}

	return 'none';
}

function resolve_vendor_uuid_pdo(PDO $pdo, ?string $vendorName, array $deviceRow = []): ?string {
    static $cache = [];

    // 1. Si el SELECT de v_devices ya trajo una columna UUID, úsala directo
    foreach (['device_vendor_uuid', 'vendor_uuid'] as $col) {
        if (!empty($deviceRow[$col]) && is_string($deviceRow[$col])) {
            return trim($deviceRow[$col]);
        }
    }

    $name = strtolower(trim((string)($vendorName ?? '')));
    if ($name === '') {
        return null;
    }

    if (array_key_exists($name, $cache)) {
        return $cache[$name];
    }

    // 2. Buscar en public.v_device_vendors (ajusta el nombre de columna si en tu BD es 'vendor')
    $stmt = $pdo->prepare(
        'SELECT device_vendor_uuid
         FROM public.v_device_vendors
         WHERE LOWER(TRIM(name)) = :name
            OR LOWER(TRIM(device_vendor_uuid::text)) = :name
         LIMIT 1'
    );
    $stmt->execute([':name' => $name]);
    $uuid = $stmt->fetchColumn();

    return $cache[$name] = ($uuid !== false && $uuid !== null && $uuid !== '')
        ? (string)$uuid
        : null;
}

function normalize_provision_keys(array $rawKeys): array {
    $flat = [];

    // Mapeo de tipos Kazoo -> FusionPBX (ajusta según tus plantillas)
    $typeMap = [
        'blf' => 'blf',
        'presence' => 'blf',
        'automata' => 'blf',
        'speed_dial' => 'speed_dial',
        'speeddial' => 'speed_dial',
        'speed dial' => 'speed_dial',
        '' => 'none',
        'none' => 'none',
        'line' => 'line',
        'parking' => 'monitored_call_park',
        'monitored call park' => 'monitored_call_park',
        'monitored_call_park' => 'monitored_call_park',
        'dtmf' => 'dtmf',
    ];

    // Detectar si viene agrupado por categoría (ej. ['line' => [...], 'memory' => [...]])
    $isGrouped = !array_is_list($rawKeys) && array_filter($rawKeys, 'is_array') !== [];

    $groups = $isGrouped ? $rawKeys : ['line' => $rawKeys];

    foreach ($groups as $groupKey => $items) {
        if (!is_array($items)) {
            continue;
        }

        $defaultCategory = is_string($groupKey) && trim($groupKey) !== '' ? strtolower(trim($groupKey)) : 'line';

        $seq = 1;
        foreach ($items as $idx => $item) {
            if (!is_array($item) || $item === []) {
                continue;
            }

            $rawType = strtolower(trim((string) ($item['type'] ?? $defaultCategory)));
            $type = $typeMap[$rawType] ?? $rawType;

            $label = trim((string) ($item['label'] ?? ''));
            $value = trim((string) ($item['value'] ?? ''));
            $extension = trim((string) ($item['extension'] ?? ''));
            $lineNum = max(1, (int) ($item['line'] ?? 1));

            // Si no es tecla de línea y viene completamente vacía, omitir
            if ($type !== 'line' && $label === '' && $value === '' && $extension === '') {
                continue;
            }

            // Resolver key_id 1-based para FusionPBX
            if (isset($item['key_id']) && is_numeric($item['key_id']) && (int) $item['key_id'] > 0) {
                $keyId = (int) $item['key_id'];
            } elseif (isset($item['index']) && is_numeric($item['index'])) {
                $keyId = ((int) $item['index'] === 0) ? 1 : (int) $item['index'] + 1;
            } elseif (is_int($idx)) {
                $keyId = $idx + 1;
            } elseif (ctype_digit((string) $idx)) {
                $keyId = ((int) $idx === 0) ? 1 : (int) $idx + 1;
            } else {
                $keyId = $seq;
            }

            $category = strtolower(trim((string) ($item['category'] ?? $defaultCategory)));
            if ($category === '') {
                $category = ($type === 'line') ? 'line' : 'memory';
            }

            $flat[] = [
                'category' => $category,
                'index' => $keyId,
                'type' => $type,
                'label' => $label,
                'value' => $value !== '' ? $value : $extension,
                'extension' => $extension !== '' ? $extension : $value,
                'line' => $lineNum,
            ];

            $seq++;
        }
    }

    return $flat;
}

function fetch_device_combo_keys(
	PDO $pdo,
	string $domainUuid,
	string $deviceUuid,
	?string $vendorUuid = null, 
        ?string $vendorName = null
): array {
	// 1. Mapa de líneas para completar teclas tipo "line" si label/value están vacíos
	$stmtLines = $pdo->prepare(
		'SELECT line_number, display_name, user_id, server_address
		 FROM public.v_device_lines
		 WHERE domain_uuid = :domain_uuid
		   AND device_uuid = :device_uuid'
	);
	$stmtLines->execute([
		':domain_uuid' => $domainUuid,
		':device_uuid' => $deviceUuid,
	]);

	$linesByNum = [];
	foreach ($stmtLines->fetchAll(PDO::FETCH_ASSOC) as $l) {
		$num = (int)($l['line_number'] ?? 0);
		if ($num > 0) {
			$linesByNum[$num] = $l;
		}
	}

	// 2. Mapa inverso de funciones del vendor (una sola vez por request/vendor)
	$fusionToKazoo = [];
	if ($vendorUuid !== null && $vendorUuid !== '') {
		$maps          = get_vendor_key_type_maps_pdo($pdo, $vendorUuid);
		$fusionToKazoo = $maps['fusion_to_kazoo'] ?? [];
	}

	// 3. Teclas del dispositivo
	$stmt = $pdo->prepare(
		'SELECT device_key_id,
		        device_key_category,
		        device_key_type,
		        device_key_line,
		        device_key_value,
		        device_key_extension,
		        device_key_label
		 FROM public.v_device_keys
		 WHERE domain_uuid = :domain_uuid
		   AND device_uuid = :device_uuid
                   AND device_key_category = :key_category
		 ORDER BY COALESCE(NULLIF(regexp_replace(device_key_id::text, \'[^0-9]\', \'\', \'g\'), \'\')::int, 0) ASC,
		          device_key_id ASC'
	);
	$stmt->execute([
		':domain_uuid' => $domainUuid,
		':device_uuid' => $deviceUuid,
                ':key_category' => 'line'
	]);

	$comboKeys = [];
        
        load_vendor_key_type_map_pdo($pdo, $vendorUuid, $vendorName);

	foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$lineNum  = max(1, (int)($row['device_key_line'] ?? 1));
		$lineInfo = $linesByNum[$lineNum] ?? null;
                $keyType = resolve_combo_key_type_label($pdo, $row, $vendorUuid, $vendorName);
                
		$label = trim((string)($row['device_key_label'] ?? ''));
		$value = trim((string)($row['device_key_value'] ?? ''));
		$ext   = trim((string)($row['device_key_extension'] ?? ''));
                $account = trim((string)($row['device_key_line'] ?? ''));

		$kazooType = map_fusion_key_type_to_kazoo_pdo(
			$row['device_key_type'] ?? null,
			$row['device_key_category'] ?? null,
			$fusionToKazoo
		);
              
//		if ($kazooType === 'line' && $lineInfo !== null) {
//			$lineUser = trim((string)($lineInfo['user_id'] ?? ''));
//			$lineName = trim((string)($lineInfo['display_name'] ?? ''));
//
//			if ($value === '') {
//				$value = $ext !== '' ? $ext : $lineUser;
//			}
//			if ($label === '') {
//				$label = $lineName !== '' ? $lineName : ($lineUser !== '' ? "Line {$lineNum} ({$lineUser})" : "Line {$lineNum}");
//			}
//		} elseif ($value === '' && $ext !== '') {
//			$value = $ext;
//		}

		$item = [ "key" => [
			'type'  => $keyType, // ($kazooType)
			'label' => $label,
			'value' => $value,
                        'account' => $account
                    ]
		];

//		if ($kazooType === 'line') {
//			$item['key']['account'] = $lineNum;
//		}

		$comboKeys[] = $item;
	}

	return $comboKeys;
}

function fetch_device_feature_keys(
	PDO $pdo,
	string $domainUuid,
	string $deviceUuid,
	?string $vendorUuid = null ,
        ?string $vendorName = null
): array {
	// 1. Mapa de líneas para completar teclas tipo "line" si label/value están vacíos
	$stmtLines = $pdo->prepare(
		'SELECT line_number, display_name, user_id, server_address
		 FROM public.v_device_lines
		 WHERE domain_uuid = :domain_uuid
		   AND device_uuid = :device_uuid'
	);
	$stmtLines->execute([
		':domain_uuid' => $domainUuid,
		':device_uuid' => $deviceUuid,
	]);

	$linesByNum = [];
	foreach ($stmtLines->fetchAll(PDO::FETCH_ASSOC) as $l) {
		$num = (int)($l['line_number'] ?? 0);
		if ($num > 0) {
			$linesByNum[$num] = $l;
		}
	}

	// 2. Mapa inverso de funciones del vendor (una sola vez por request/vendor)
	$fusionToKazoo = [];
	if ($vendorUuid !== null && $vendorUuid !== '') {
		$maps          = get_vendor_key_type_maps_pdo($pdo, $vendorUuid);
		$fusionToKazoo = $maps['fusion_to_kazoo'] ?? [];
	}

	// 3. Teclas del dispositivo
	$stmt = $pdo->prepare(
		'SELECT device_key_id,
		        device_key_category,
		        device_key_type,
		        device_key_line,
		        device_key_value,
		        device_key_extension,
		        device_key_label
		 FROM public.v_device_keys
		 WHERE domain_uuid = :domain_uuid
		   AND device_uuid = :device_uuid
                   AND device_key_category = :key_category
		 ORDER BY COALESCE(NULLIF(regexp_replace(device_key_id::text, \'[^0-9]\', \'\', \'g\'), \'\')::int, 0) ASC,
		          device_key_id ASC'
	);
	$stmt->execute([
		':domain_uuid' => $domainUuid,
		':device_uuid' => $deviceUuid,
                ':key_category' => 'memory'
	]);

	$featureKeys = [];
        
        load_vendor_key_type_map_pdo($pdo, $vendorUuid, $vendorName);

	foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$lineNum  = max(1, (int)($row['device_key_line'] ?? 1));
		$lineInfo = $linesByNum[$lineNum] ?? null;
                $keyType = resolve_combo_key_type_label($pdo, $row, $vendorUuid, $vendorName);
                
		$label = trim((string)($row['device_key_label'] ?? ''));
		$value = trim((string)($row['device_key_value'] ?? ''));
		$ext   = trim((string)($row['device_key_extension'] ?? ''));
                $account = trim((string)($row['device_key_line'] ?? ''));

//		$kazooType = map_fusion_key_type_to_kazoo_pdo(
//			$row['device_key_type'] ?? null,
//			$row['device_key_category'] ?? null,
//			$fusionToKazoo
//		);
               
//		if ($kazooType === 'line' && $lineInfo !== null) {
//			$lineUser = trim((string)($lineInfo['user_id'] ?? ''));
//			$lineName = trim((string)($lineInfo['display_name'] ?? ''));
//
//			if ($value === '') {
//				$value = $ext !== '' ? $ext : $lineUser;
//			}
//			if ($label === '') {
//				$label = $lineName !== '' ? $lineName : ($lineUser !== '' ? "Line {$lineNum} ({$lineUser})" : "Line {$lineNum}");
//			}
//		} elseif ($value === '' && $ext !== '') {
//			$value = $ext;
//		}

		$item = [ "key" => [
			'type'  => $keyType, // ($kazooType)
			'label' => $label,
			'value' => $value,
                        'account' => $account
                    ]
		];

//		if ($kazooType === 'line') {
//			$item['key']['account'] = $lineNum;
//		}

		$featureKeys[] = $item;
	}

	return $featureKeys;
}

function fetch_device_combo_keys_old(PDO $pdo, string $domainUuid, string $deviceUuid): array {
    $stmt = $pdo->prepare(
            'SELECT device_key_id,
                                device_key_category,
                                device_key_type,
                                device_key_line,
                                device_key_value,
                                device_key_extension,
                                device_key_label
                         FROM public.v_device_keys
                         WHERE domain_uuid = :domain_uuid
                           AND device_uuid = :device_uuid
                           AND device_key_category = :key_category
                         ORDER BY COALESCE(NULLIF(regexp_replace(device_key_id::text, \'[^0-9]\', \'\', \'g\'), \'\')::int, 0) ASC,
                                  device_key_id ASC'
    );
    $stmt->execute([
        ':domain_uuid' => $domainUuid,
        ':device_uuid' => $deviceUuid,
        ':key_category' => 'line'
    ]);

    $comboKeys = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $type = strtolower(trim((string) ($row['device_key_type'] ?? '-1')));
        $category = strtolower(trim((string) ($row['device_key_category'] ?? 'line')));
        $value = (string) ($row['device_key_value'] ?? '');
        $extension = (string) ($row['device_key_extension'] ?? '');
        $label = (string) ($row['device_key_label'] ?? '');
        $lineNum = (int) ($row['device_key_line'] ?? 1);
        $account = (int) ($row['device_key_line'] ?? 1);
        $id = (int) ($row['device_key_id'] ?? 1);

        // Mapeo básico de tipos de FusionPBX -> Kazoo/provisioner
        $kazooType = match ($type) {
            'blf', 'automata', 'presence' => 'blf',
            'speed_dial', 'speed dial', 'speeddial' => 'speed_dial',
            'line', 'monitored call park' => $type,
            default => $type ?: 'none',
        };

        $item = [
            "key" => [
                'type' => $kazooType,
                "account" => $account,
                'label' => $label,
                'value' => $value !== '' ? $value : $extension,
            ]
        ];

        //		if ($kazooType === 'line') {
        //			$item['line'] = max(1, $lineNum);
        //		}
        $comboKeys[] = $item;
    }
    ksort($comboKeys, SORT_NUMERIC);
    return $comboKeys;
}


function fetch_device_feature_keys_old(PDO $pdo, string $domainUuid, string $deviceUuid): array {
    $stmt = $pdo->prepare(
            'SELECT device_key_id,
                                device_key_category,
                                device_key_type,
                                device_key_line,
                                device_key_value,
                                device_key_extension,
                                device_key_label
                         FROM public.v_device_keys
                         WHERE domain_uuid = :domain_uuid
                           AND device_uuid = :device_uuid
                           AND device_key_category = :key_category
                         ORDER BY COALESCE(NULLIF(regexp_replace(device_key_id::text, \'[^0-9]\', \'\', \'g\'), \'\')::int, 0) ASC,
                                  device_key_id ASC'
    );
    $stmt->execute([
        ':domain_uuid' => $domainUuid,
        ':device_uuid' => $deviceUuid,
        ':key_category' => 'memory'
    ]);

    $featureKeys = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $type = strtolower(trim((string) ($row['device_key_type'] ?? '-1')));
        $category = strtolower(trim((string) ($row['device_key_category'] ?? 'memory')));
        $value = (string) ($row['device_key_value'] ?? '');
        $extension = (string) ($row['device_key_extension'] ?? '');
        $label = (string) ($row['device_key_label'] ?? '');
        $lineNum = (int) ($row['device_key_line'] ?? 1);
        $account = (int) ($row['device_key_line'] ?? 1);
        $id = (int) ($row['device_key_id'] ?? 1);

        // Mapeo básico de tipos de FusionPBX -> Kazoo/provisioner
        $kazooType = match ($type) {
            'blf', 'automata', 'presence' => 'blf',
            'speed_dial', 'speed dial', 'speeddial' => 'speed_dial',
            'line', 'monitored call park' => $type,
            default => $type ?: 'none',
        };

        $item = [
            "key" => [
                'type' => $kazooType,
                "account" => $account,
                'label' => $label,
                'value' => $value !== '' ? $value : $extension,
            ]
        ];

        //		if ($kazooType === 'line') {
        //			$item['line'] = max(1, $lineNum);
        //		}
        $featureKeys[] = $item;
    }
    ksort($featureKeys, SORT_NUMERIC);
    return $featureKeys;
}

function fetch_device_lines_for_ui(PDO $pdo, string $domainUuid, string $deviceUuid): array {
    $stmt = $pdo->prepare(
            'SELECT line_number, server_address, display_name, user_id, auth_id, password, enabled, sip_transport, register_expires
                 FROM public.v_device_lines
                 WHERE domain_uuid = :domain_uuid
                   AND device_uuid = :device_uuid
                 ORDER BY line_number ASC'
    );
    $stmt->execute([
        ':domain_uuid' => $domainUuid,
        ':device_uuid' => $deviceUuid,
    ]);

    $lines = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rawNum = (int) ($row['line_number'] ?? 1);
        $uiIndex = max(0, $rawNum - 1); // 1 -> 0, 2 -> 1, 3 -> 2

        $lines[$uiIndex] = [
            'basic' => [
                'enabled' => filter_var($row['enabled'], FILTER_VALIDATE_BOOLEAN),
                'display_name' => (string) ($row['display_name'] ?? ''),
                'transport' => (string) ($row['sip_transport'] ?? 'udp'),
                'expire' => (string) ($row['register_expires'] ?? '300'),
            ],
            'sip' => [
                'username' => (string) ($row['user_id'] ?? ''),
                'password' => (string) ($row['password'] ?? ''),
                'realm' => (string) ($row['server_address'] ?? ''),
            ],
        ];
    }

    ksort($lines, SORT_NUMERIC);
    return $lines;
}

function resolve_device_model_from_db(
        //    ?PDO $pdo,
        //    ?PDO $pdo,
        ?string $vendor,
        ?string $model,
        ?string $template = null
): array {
    static $cache = [];
    $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            getenv('FUSION_PG_HOST') ?: 'prov-fusion.lxd',
            getenv('FUSION_PG_PORT') ?: '5432',
            getenv('FUSION_PG_DB') ?: 'fusionpbx'
    );
    $user = getenv('FUSION_PG_USER') ?: 'fusionpbx';
    $pass = getenv('FUSION_PG_PASS') ?: 'f55QjnP9RCdFxD7fHx5r8kBZ0';
    $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    $normBrand = strtolower(trim((string) ($vendor ?? '')));
    $normModel = strtolower(trim((string) ($model ?? '')));

    // Si no viene model explícito, intentar extraerlo de template (ej. "yealink/t4/t46g" o "yealink/t46g")
    if ($normModel === '' && $template !== null && trim($template) !== '') {
        $parts = array_values(array_filter(
                        array_map('trim', preg_split('#[/:]#', $template) ?: []),
                        static fn(string $v): bool => $v !== ''
                ));
        if ($parts !== []) {
            $normModel = strtolower((string) end($parts));
            if ($normBrand === '' && count($parts) >= 2) {
                $normBrand = strtolower($parts[0]);
            }
        }
    }

    $cacheKey = $normBrand . '|' . $normModel;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $row = null;

    if ($normBrand !== '' && $normModel !== '') {
        // 1) Coincidencia exacta por marca + modelo (ajustar nombres de columnas si difieren)
        $stmt = $pdo->prepare(
                'SELECT brand, family, model
                     FROM public.models
                     WHERE LOWER(TRIM(brand)) = :brand
                       AND LOWER(TRIM(model)) = :model
                     LIMIT 1'
        );
        $stmt->execute([
            ':brand' => $normBrand,
            ':model' => $normModel,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        // 2) Fallback: buscar por alias/código normalizado si tu tabla tiene columna o JSON
        if ($row === null) {
            $modelCompact = preg_replace('/[^a-z0-9]/', '', $normModel) ?? $normModel;
            $stmtAlt = $pdo->prepare(
                    'SELECT brand, family, model
                         FROM public.models
                         WHERE LOWER(TRIM(brand)) = :brand
                           AND REGEXP_REPLACE(LOWER(model), \'[^a-z0-9]\', \'\', \'g\') = :model_compact
                         LIMIT 1'
            );
            $stmtAlt->execute([
                ':brand' => $normBrand,
                ':model_compact' => $modelCompact,
            ]);
            $row = $stmtAlt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    }

    if ($row !== null) {
        $result = [
            'brand' => strtolower(trim((string) ($row['brand'] ?? $normBrand))),
            'family' => strtolower(trim((string) ($row['family'] ?? ''))),
            'model' => strtolower(trim((string) ($row['model'] ?? $normModel))),
            'matched_in_db' => true,
        ];
        return $cache[$cacheKey] = $result;
    }

    // 3) Fallback si no está en public.models (mantiene compatibilidad con device_template)
    $fallbackFamily = '';
    if ($template !== null && trim($template) !== '') {
        $parts = array_values(array_filter(
                        array_map('trim', preg_split('#[/:]#', $template) ?: []),
                        static fn(string $v): bool => $v !== ''
                ));
        if (count($parts) >= 3) {
            $fallbackFamily = strtolower($parts[1]);
        }
    }

    $result = [
        'brand' => $normBrand,
        'family' => $fallbackFamily,
        'model' => $normModel,
        'matched_in_db' => false,
    ];

    return $cache[$cacheKey] = $result;
}

function merge_account_payload(array $base, array $incoming): array {
    foreach ($incoming as $key => $value) {
        if (
                isset($base[$key]) && is_array($base[$key]) && is_array($value) && !array_is_list($base[$key]) && !array_is_list($value)
        ) {
            $base[$key] = merge_account_payload($base[$key], $value);
            continue;
        }

        // Merge posicional de listas (ej. settings.lines[0].sip.realm)
        if (
                isset($base[$key]) && is_array($base[$key]) && is_array($value) && array_is_list($base[$key]) && array_is_list($value)
        ) {
            foreach ($value as $idx => $item) {
                if (isset($base[$key][$idx]) && is_array($base[$key][$idx]) && is_array($item)) {
                    $base[$key][$idx] = merge_account_payload($base[$key][$idx], $item);
                } else {
                    $base[$key][$idx] = $item;
                }
            }
            continue;
        }

        $base[$key] = $value;
    }

    return $base;
}

function normalize_mac(string $mac): string {
    return strtolower(preg_replace('/[^a-f0-9]/i', '', $mac) ?? '');
}

$cleanPath = rtrim($path, '/');

function resolve_device_model_info(array $row): array {
    $brand = strtolower(trim((string) ($row['device_vendor'] ?? '')));
    $family = '';
    $model = '';

    $tpl = trim((string) ($row['device_template'] ?? ''));
    if ($tpl !== '') {
        $parts = array_values(array_filter(array_map('trim', preg_split('#[/:]#', $tpl)), static fn($v) => $v !== ''));
        if (count($parts) >= 3) {
            $brand = $brand ?: strtolower($parts[0]);
            $family = strtolower($parts[1]);
            $model = strtolower($parts[2]);
        } elseif (count($parts) === 2) {
            $brand = $brand ?: strtolower($parts[0]);
            $model = strtolower($parts[1]);
        } else {
            $model = strtolower($parts[0]);
        }
    }
    if ($family === '' && $model !== '') {
        $family = infer_device_family($brand, $model);
    }

    return [
        'brand' => $brand,
        'family' => $family,
        'model' => $model,
    ];
}

function parse_fusion_template(?string $template, ?string $vendor): array {
    $brand = strtolower(trim((string) ($vendor ?? '')));
    $family = '';
    $model = '';

    $tpl = trim((string) ($template ?? ''));
    if ($tpl !== '') {
        $parts = preg_split('#[/:]#', $tpl);
        $parts = array_values(array_filter(array_map('trim', $parts), static fn($v) => $v !== ''));

        if (count($parts) >= 3) {
            $brand = $brand ?: strtolower($parts[0]);
            $family = strtolower($parts[1]);
            $model = strtolower($parts[2]);
        } elseif (count($parts) === 2) {
            $brand = $brand ?: strtolower($parts[0]);
            $model = strtolower($parts[1]);
        } else {
            $model = strtolower($parts[0]);
        }
    }

    if ($family === '' && $model !== '') {
        $family = infer_device_family($brand, $model);
    }

    return [
        'brand' => $brand,
        'family' => $family,
        'model' => $model,
    ];
}

function infer_device_family(string $brand, string $model): string {
    $brand = strtolower(trim($brand));
    $model = strtolower(trim($model));

    // Tablas/prefijos exactos primero (evita que 'gxp' o 't4' choquen con otros)
    $exactMap = [
        'grandstream' => [
            'gxv3240' => 'gxv',
            'gxp2170' => 'gxp',
            'wp810' => 'wp',
        ],
        'yealink' => [
            't38g' => 't3x',
            't26p' => 't2x',
            't46g' => 't4x',
            't46u' => 't4x',
        ],
        'snom' => [
            'd715' => 'd',
        ],
        'cisco' => [
            'spa122' => 'spa',
        ],
        'groundwire' => [
            'default' => 'default',
        ],
    ];

    if (isset($exactMap[$brand][$model])) {
        return $exactMap[$brand][$model];
    }

    // Fallback por prefijo de modelo
    $prefixMap = [
        'grandstream' => ['gxv', 'gxp', 'grp', 'dp', 'ht', 'wp'],
        'yealink' => ['t5', 't4', 't3', 't2', 'cp', 'w'],
        'snom' => ['d7', 'd3', 'm'],
        'cisco' => ['spa', 'mpp', 'cp'],
    ];

    foreach ($prefixMap[$brand] ?? [] as $prefix) {
        if (str_starts_with($model, $prefix)) {
            return $prefix;
        }
    }

    return '';
}

function normalize_device_lines_payload($rawLines): array {
    if (!is_array($rawLines)) {
        return [];
    }

    $normalized = [];

    foreach ($rawLines as $key => $line) {
        if (!is_array($line) || $line === []) {
            continue;
        }

        $sip = is_array($line['sip'] ?? null) ? $line['sip'] : [];

        // Determinar número de línea:
        // - Si viene line_number explícito > 0, se respeta.
        // - Si la clave es numérica (0, 1, 2...), se convierte a 1-based (0 -> 1, 1 -> 2).
        // - Si la clave es tipo "line_1" o "1", se extrae el dígito.
        if (isset($line['line_number']) && is_numeric($line['line_number']) && (int) $line['line_number'] >= 0) {
            $lineNumber = (int) $line['line_number'];
        } elseif (is_int($key) || ctype_digit((string) $key)) {
            $idx = (int) $key;
            $lineNumber = ($idx === 0) ? 1 : $idx + 1; // ajusta aquí si tu payload ya usa 1, 2, 3
        } elseif (preg_match('/(\d+)/', (string) $key, $m)) {
            $num = (int) $m[1];
            $lineNumber = max(1, $num);
        } else {
            $lineNumber = count($normalized) + 1;
        }

        $normalized[] = [
            'line_number' => $lineNumber,
            'server_address' => (string) ($sip['realm'] ?? $sip['server'] ?? $line['server_address'] ?? ''),
            'outbound_proxy' => (string) ($sip['proxy'] ?? $line['outbound_proxy'] ?? ''),
            'display_name' => (string) ($line['basic']['display_name'] ?? $line['display_name'] ?? ''),
            'user_id' => (string) ($sip['username'] ?? $line['user_id'] ?? ''),
            'auth_id' => (string) ($sip['auth_id'] ?? $sip['username'] ?? $line['auth_id'] ?? ''),
            'password' => (string) ($sip['password'] ?? $line['password'] ?? ''),
            'enabled' => array_key_exists('enabled', $line) ? (bool) $line['enabled'] : true,
        ];
    }

    return $normalized;
}

if ($method === 'GET' && preg_match('#^/api/devices/([a-f0-9-]{32,36})$#i', $cleanPath, $m)) {
    $accountId = $m[1];
    $domainUuid = $accountId;
    $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    $sql = 'SELECT device_address, device_vendor, device_template,device_enabled
                        FROM public.v_devices
                        WHERE domain_uuid = :domain_uuid
                        ORDER BY device_address ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':domain_uuid' => $domainUuid]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $data = array_map(static function (array $d): array {
        //	$parsed = parse_fusion_template($d['device_template'] ?? null, $d['device_vendor'] ?? null);
        $parsed = resolve_device_model_from_db($d['device_vendor'] ?? null, $d['device_model'] ?? null, $d['device_template'] ?? null);

        return [
            'mac_address' => $d['device_address'],
            'brand' => $parsed['brand'],
            'family' => $parsed['family'],
            'model' => $parsed['model'],
            'template' => $d['device_template'],
            'enabled' => (bool) $d['device_enabled'],
        ];
    }, $rows);

    echo json_encode([
        'status' => 'success',
        'data' => $data,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'GET' && preg_match('#^/api/devices/([a-f0-9-]{32,36})/([a-f0-9:.-]{12,17})$#i', $cleanPath, $m)) {
    $accountId = $m[1];
    $macClean = normalize_mac($m[2]);
    $domainUuid = $accountId;
    $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    if (strlen($macClean) !== 12) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Invalid MAC address']);
        exit;
    }

    $stmt = $pdo->prepare(
            'SELECT device_uuid, domain_uuid, device_address, device_vendor, device_model, device_template, device_enabled
                 FROM public.v_devices
                 WHERE domain_uuid = :domain_uuid
                   AND LOWER(REGEXP_REPLACE(device_address, \'[^a-fA-F0-9]\', \'\', \'g\')) = :mac
                 LIMIT 1'
    );
    $stmt->execute([
        ':domain_uuid' => $domainUuid,
        ':mac' => $macClean,
    ]);
    $device = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$device) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'Device not found']);
        exit;
    }
     $modelInfo = resolve_device_model_from_db($device['device_vendor'], $device['device_model'], $device['device_template']);
   // $vendorName = $brand !== '' ? $brand : ($device['device_vendor'] ?? null);
    $vendorName = $device['device_vendor'] ?? null ;
    $vendorUuid = resolve_vendor_uuid_pdo($pdo, $vendorName, $device);

    $comboKeys = fetch_device_combo_keys($pdo, $domainUuid, $device['device_uuid'],$vendorUuid,$vendorName);
    $featureKeys = fetch_device_feature_keys($pdo, $domainUuid, $device['device_uuid'],$vendorUuid,$vendorName);

    $stmtSettings = $pdo->prepare(
            'SELECT device_setting_category, device_setting_subcategory, device_setting_name, device_setting_value, device_setting_enabled
                 FROM public.v_device_settings
                 WHERE device_uuid = :device_uuid
                 ORDER BY device_setting_category, device_setting_subcategory'
    );
    $stmtSettings->execute([':device_uuid' => $device['device_uuid']]);

    //    $modelInfo = resolve_device_model_info($device);
   

    $lines = fetch_device_lines_for_ui($pdo, $domainUuid, $device['device_uuid']);
    //       $lines = normalize_device_lines_payload($rawLines);
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(200);

    echo json_encode([
        'status' => 'success',
        'data' => [
            'mac_address' => normalize_mac((string) $device['device_address']),
            'brand' => $modelInfo['brand'],
            'family' => $modelInfo['family'],
            'model' => $modelInfo['model'],
            'enabled' => (bool) $device['device_enabled'],
            //            'settings' => ["lines" => $lines, "settings" => $stmtSettings->fetchAll(PDO::FETCH_ASSOC)], // $stmtSettings->fetchAll(PDO::FETCH_ASSOC),
            'settings' => ["lines" => $lines, "combo_keys" => $comboKeys, 'feature_keys' => $featureKeys ], // $stmtSettings->fetchAll(PDO::FETCH_ASSOC),
        ],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}


if ($method === 'GET' && preg_match('#^/api/accounts/([a-f0-9-]{32,36})$#i', $cleanPath, $m)) {
    $accountId = $m[1];
    $domainUuid = $accountId;

    // 1. Dominio base (realm / domain_name)
    $stmtDomain = $pdo->prepare(
            'SELECT domain_uuid, domain_name
                 FROM public.v_domains
                 WHERE domain_uuid = :domain_uuid
                 LIMIT 1'
    );
    $stmtDomain->execute([':domain_uuid' => $domainUuid]);
    $domain = $stmtDomain->fetch(PDO::FETCH_ASSOC);

    if (!$domain) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'Account not found']);
        exit;
    }

    // 2. Ajustes relevantes en v_domain_settings
    $stmtSettings = $pdo->prepare(
            'SELECT domain_setting_category, domain_setting_subcategory, domain_setting_value
                 FROM public.v_domain_settings
                 WHERE domain_uuid = :domain_uuid
                   AND domain_setting_enabled = true
                   AND (
                       (domain_setting_category = \'domain\' AND domain_setting_subcategory = \'time_zone\')
                       OR (domain_setting_category = \'provision\' AND domain_setting_subcategory = \'sip_realm\')
                   )'
    );
    $stmtSettings->execute([':domain_uuid' => $domainUuid]);

    $timezone = 'America/Santo_Domingo';
    $realm = (string) ($domain['domain_name'] ?? '');

    foreach ($stmtSettings->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cat = $row['domain_setting_category'];
        $sub = $row['domain_setting_subcategory'];
        $val = trim((string) ($row['domain_setting_value'] ?? ''));

        if ($cat === 'domain' && $sub === 'time_zone' && $val !== '') {
            $timezone = $val;
        }
        if ($cat === 'provision' && $sub === 'sip_realm' && $val !== '') {
            $realm = $val;
        }
    }

    // 3. Respuesta lista para merge en el cliente
    echo json_encode([
        'status' => 'success',
        'data' => [
            'settings' => [
                'lines' => [
                    [
                        'sip' => [
                            'realm' => $realm,
                        ],
                    ],
                ],
                'datetime' => [
                    'time' => [
                        'timezone' => $timezone,
                    ],
                ],
            ],
        ],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'GET' && preg_match('#^/api/resellers/([a-f0-9-]{32,36})$#i', $cleanPath, $m)) {
    $accountId = $m[1];
    $domainUuid = $accountId;

    // 1. Dominio base (realm / domain_name)
    $stmtDomain = $pdo->prepare(
            'SELECT domain_uuid, domain_name
                 FROM public.v_domains
                 WHERE domain_uuid = :domain_uuid
                 LIMIT 1'
    );
    $stmtDomain->execute([':domain_uuid' => $domainUuid]);
    $domain = $stmtDomain->fetch(PDO::FETCH_ASSOC);

    if (!$domain) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'Account not found']);
        exit;
    }

    // 2. Ajustes relevantes en v_domain_settings
    $stmtSettings = $pdo->prepare(
            'SELECT domain_setting_category, domain_setting_subcategory, domain_setting_value
                 FROM public.v_domain_settings
                 WHERE domain_uuid = :domain_uuid
                   AND domain_setting_enabled = true
                   AND (
                       (domain_setting_category = \'domain\' AND domain_setting_subcategory = \'time_zone\')
                       OR (domain_setting_category = \'provision\' AND domain_setting_subcategory = \'sip_realm\')
                   )'
    );
    $stmtSettings->execute([':domain_uuid' => $domainUuid]);

    $timezone = 'America/Santo_Domingo';
    $realm = (string) ($domain['domain_name'] ?? '');

    foreach ($stmtSettings->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cat = $row['domain_setting_category'];
        $sub = $row['domain_setting_subcategory'];
        $val = trim((string) ($row['domain_setting_value'] ?? ''));

        if ($cat === 'domain' && $sub === 'time_zone' && $val !== '') {
            $timezone = $val;
        }
        if ($cat === 'provision' && $sub === 'sip_realm' && $val !== '') {
            $realm = $val;
        }
    }

    // 3. Respuesta lista para merge en el cliente
    echo json_encode([
        'status' => 'success',
        'data' => [
            'settings' => [
                'lines' => [
                    [
                        'sip' => [
                            'realm' => $realm,
                        ],
                    ],
                ],
                'datetime' => [
                    'time' => [
                        'timezone' => $timezone,
                    ],
                ],
            ],
        ],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'POST' && preg_match('#^/api/devices/([a-f0-9-]{32,36})/([a-f0-9:.-]{12,17})$#i', $cleanPath, $m)) {

    $accountId = $m[1];
    $macClean = normalize_mac($m[2]);
    $domainUuid = $accountId;

    if (strlen($macClean) !== 12) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Invalid MAC address']);
        exit;
    }

    $rawBody = file_get_contents('php://input');
    try {
        $decoded = json_decode($rawBody ?: '{}', true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Invalid JSON payload']);
        exit;
    }

    $payload = is_array($decoded['data'] ?? null) ? $decoded['data'] : $decoded;

    $rawSettings = $payload['settings'] ?? null;
    $hasSettings = is_array($rawSettings) && $rawSettings !== [];
    $hasLinesPayload = !empty($payload['settings']['lines'] && is_array($payload['settings']['lines']));
    $hasKeysPayload = !empty($payload['settings']['combo_keys']) && is_array($payload['settings']['combo_keys']);
    

    // 1. Buscar dispositivo existente en FusionPBX
    $stmt = $pdo->prepare(
            'SELECT device_uuid, device_vendor, device_model, device_template, device_enabled
                 FROM public.v_devices
                 WHERE domain_uuid = :domain_uuid
                   AND LOWER(REGEXP_REPLACE(device_address, \'[^a-fA-F0-9]\', \'\', \'g\')) = :mac
                 LIMIT 1'
    );
    $stmt->execute([
        ':domain_uuid' => $domainUuid,
        ':mac' => $macClean,
    ]);
    $device = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$device) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'Device not found']);
        exit;
    }

    $deviceUuid = $device['device_uuid'];

    // 2. Resolver brand / family / model y validar contra allowlist de providers.json
    $brand = strtolower(trim((string) ($payload['brand'] ?? $device['device_vendor'] ?? '')));
    $family = strtolower(trim((string) ($payload['family'] ?? '')));
    $model = strtolower(trim((string) ($payload['model'] ?? '')));
    $vendorName = $device['device_vendor'] ?? null ;
    $vendorUuid = resolve_vendor_uuid_pdo($pdo, $vendorName, $device);

    //    $template = build_fusion_template_from_model($brand, $family, $model)
    //        ?: (string)$device['device_template'];

    $template = (string) $device['device_template'];

    $enabled = array_key_exists('enabled', $payload) ? (bool) $payload['enabled'] : (bool) $device['device_enabled'];

    $pdo->beginTransaction();

    try {


        // 3. Actualizar cabecera en public.v_devices
        $updDevice = $pdo->prepare(
                'UPDATE public.v_devices
                     SET device_vendor      = COALESCE(NULLIF(:vendor, \'\'), device_vendor),
                         device_template    = COALESCE(NULLIF(:template, \'\'), device_template),                
                         device_enabled     = :enabled
                     WHERE device_uuid = :device_uuid
                       AND domain_uuid = :domain_uuid'
        );
        $updDevice->execute([
            ':vendor' => $brand,
            ':template' => $template,
            ':enabled' => $enabled ? 'true' : 'false',
            ':device_uuid' => $deviceUuid,
            ':domain_uuid' => $domainUuid,
        ]);
        
        
        $rawKeys = $payload['settings']['combo_keys'] ?? ($payload['settings']['combo_keys'] ?? ($payload['settings']['keys'] ?? ($payload['provision']['combo_keys'] ?? ($payload['provision']['keys'] ?? []))));
        $rawKeysfeature = $payload['settings']['feature_keys'] ?? ($payload['settings']['feature_keys'] ?? ($payload['settings']['keys'] ?? ($payload['provision']['feature_keys'] ?? ($payload['provision']['keys'] ?? []))));
        
        if ($hasKeysPayload && is_array($rawKeys) && $rawKeys !== []) {
            $flatKeys = normalize_provision_keys($rawKeys);
               
            if ($flatKeys !== []) {
                $pdo->prepare(
                        'DELETE FROM public.v_device_keys
             WHERE domain_uuid = :domain_uuid AND device_uuid = :device_uuid'
                )->execute([
                    ':domain_uuid' => $domainUuid,
                    ':device_uuid' => $deviceUuid,
                ]);

                $insKey = $pdo->prepare(
                        'INSERT INTO public.v_device_keys (
                 device_key_uuid, domain_uuid, device_uuid,
                 device_key_category, device_key_id, device_key_vendor,
                 device_key_type, device_key_label, device_key_value,
                 device_key_extension, device_key_line
             ) VALUES (
                 gen_random_uuid(), :domain_uuid, :device_uuid,
                 :category, :key_id, :key_vendor,
                 :type, :label, :value,
                 :extension, :key_line
             )'
                );
                 $vendorName = $device['device_vendor'] ?? null ;
                $vendorUuid = resolve_vendor_uuid_pdo($pdo, $vendorName, $device);    
                $vendorValue = $brand !== '' ? $brand : (string) ($device['device_vendor'] ?? '');
                $inserted = 0;

                foreach ($rawKeys as $index => $k) {
                    
                    $incomingType = strtolower(trim((string)($k['type'] ?? '')));

               	$fusionKeyValue = resolve_vendor_key_function_value_pdo(
                            $pdo,
                            $incomingType,
                            $vendorUuid,
                            $vendorValue,
                            $incomingType //!== '' ? $incomingType : 'line'
                    );
                    $conn_pg = get_pg_connection();
                    
                    
                    $keyType     = strtolower(trim((string)($k['type'] ?? 'none')));
                    $keyValue = get_vendor_key_type_pgsql($conn_pg,$vendorUuid,$keyType);
                    $fusion_key_type = get_vendor_key_type_pgsql($conn_pg, $vendorUuid, $k['key']['type'] ?? null);
                    
                    $keyCategory = strtolower(trim((string)($k['category'] ?? '')));
//                   if ($keyType !== 'line' && ($keyCategory === '' || $keyCategory === 'memory')) {
//                        $keyCategory = 'memory';
//                   } 
                   $keys = $k['key'];
                   
                //    file_put_contents('/var/www/phoneprov-api/provision-keys.log',$keyValue);
                   $insKey->execute([
                        ':domain_uuid' => $domainUuid,
                        ':device_uuid' => $deviceUuid,
                        ':category'    => 'line', //!== '' ? $keyCategory : 'memory',
                        ':key_id'      => $index + 1,
                        ':key_vendor'  => $vendorValue,
                        ':type'        => $fusion_key_type,
                        ':label'       => $keys['label'],
                        ':value'       => $keys['value'],
                        ':extension'   => $keys['value']    ,
                        ':key_line'    => $keys['account'],
                    ]); 
                   
                }
                
                if ($pdo->inTransaction()) {
                    $pdo->commit();
                }
                
                foreach ($rawKeysfeature as $index => $k) {
                    
                    $incomingType = strtolower(trim((string)($k['type'] ?? '')));

               	$fusionKeyValue = resolve_vendor_key_function_value_pdo(
                            $pdo,
                            $incomingType,
                            $vendorUuid,
                            $vendorValue,
                            $incomingType //!== '' ? $incomingType : 'line'
                    );
                    $conn_pg = get_pg_connection();
                    
                    
                    $keyType     = strtolower(trim((string)($k['type'] ?? 'none')));
                    $fusion_key_type = get_vendor_key_type_pgsql($conn_pg, $vendorUuid, $k['key']['type'] ?? null);
                    $keyValue = get_vendor_key_type_pgsql($conn_pg,$vendorUuid,$keyType);
                    
                    $keyCategory = strtolower(trim((string)($k['category'] ?? '')));
//                   if ($keyType !== 'line' && ($keyCategory === '' || $keyCategory === 'memory')) {
//                        $keyCategory = 'memory';
//                   } 
                   $keys = $k['key'];
                   
                //    file_put_contents('/var/www/phoneprov-api/provision-keys.log',$keyValue);
                   $insKey->execute([
                        ':domain_uuid' => $domainUuid,
                        ':device_uuid' => $deviceUuid,
                        ':category'    => 'memory', //!== '' ? $keyCategory : 'memory',
                        ':key_id'      => $index + 1,
                        ':key_vendor'  => $vendorValue,
                        ':type'        => $fusion_key_type,
                        ':label'       => $keys['label'] ?? $keys['value'],
                        ':value'       => $keys['value'],
                        ':extension'   => $keys['value'] ?? '100',
                        ':key_line'    => $keys['account'],
                    ]); 
                   
                }

                if ($pdo->inTransaction()) {
                    $pdo->commit();
                }
            }

            $lines = fetch_device_lines_for_ui($pdo, $domainUuid, $deviceUuid);
            $comboKeys = fetch_device_combo_keys($pdo, $domainUuid, $deviceUuid);

            if (ob_get_level()) {
                ob_clean();
            }
//            header('Content-Type: application/json; charset=utf-8');
//            echo json_encode([
//                'status' => 'success',
//                'data' => [
//                    'mac_address' => $macClean,
//                    'brand' => $brand,
//                    'family' => $family,
//                    'model' => $model,
//                    'enabled' => $enabled,
//                    'settings' => [
//                        'lines' => $lines,
//                        'combo_keys' => $rawKeys,
//                        'feature_keys' => $rawKeysfeature
//                    ],
//                ],
//                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
//            exit;
        }
        

        /*        if ($hasSettings) {
          // 4. Extraer settings permitidos (ej. audio, codecs, keys) y hacer upsert en v_device_settings
          $settingsToSave = extract_allowed_device_settings($payload, $brand, $family, $model);

          $upsertSetting = $pdo->prepare(
          'INSERT INTO public.v_device_settings (
          device_setting_uuid,
          domain_uuid,
          device_uuid,
          device_setting_category,
          device_setting_subcategory,
          device_setting_name,
          device_setting_value,
          device_setting_enabled
          )
          VALUES (
          gen_random_uuid(),
          :domain_uuid,
          :device_uuid,
          :category,
          :subcategory,
          :name,
          :value,
          true
          )
          ON CONFLICT (domain_uuid, device_uuid, device_setting_category, device_setting_subcategory)
          DO UPDATE SET
          device_setting_value   = EXCLUDED.device_setting_value,
          device_setting_enabled = true'
          );

          foreach ($settingsToSave as $s) {
          $upsertSetting->execute([
          ':domain_uuid' => $domainUuid,
          ':device_uuid' => $deviceUuid,
          ':category' => $s['category'],
          ':subcategory' => $s['subcategory'],
          ':name' => $s['name'],
          ':value' => (string) $s['value'],
          ]);
          }
          } */
        // 1) Sincronizar public.v_device_lines solo si el payload incluye líneas
        if ($hasLinesPayload) {
            $rawLines = $payload['settings']['lines'] ?? ($payload['settings']['lines'] ?? null);

            $lines = normalize_device_lines_payload($rawLines);

            if ($lines !== []) {
                $pdo->prepare(
                        'DELETE FROM public.v_device_lines
                 WHERE domain_uuid = :domain_uuid AND device_uuid = :device_uuid'
                )->execute([
                    ':domain_uuid' => $domainUuid,
                    ':device_uuid' => $deviceUuid,
                ]);

                $insLine = $pdo->prepare(
                        'INSERT INTO public.v_device_lines (
                     device_line_uuid, domain_uuid, device_uuid,
                     line_number, server_address, label,
                     display_name, user_id, auth_id, password, enabled
                 ) VALUES (
                     gen_random_uuid(), :domain_uuid, :device_uuid,
                     :line_number, :server_address, :display_name, :display_name, :user_id,
                     :auth_id, :password, :enabled
                 )'
                );

                foreach ($lines as $line) {
                    $insLine->execute([
                        ':domain_uuid' => $domainUuid,
                        ':device_uuid' => $deviceUuid,
                        ':line_number' => $line['line_number'],
                        ':server_address' => $line['server_address'],
                        ':display_name' => $line['display_name'],
                        ':display_name' => $line['display_name'],
                        ':user_id' => $line['user_id'],
                        ':auth_id' => $line['auth_id'],
                        ':password' => $line['password'],
                        ':enabled' => $line['enabled'] ? 'true' : 'false',
                    ]);
                }
            
            }
         if ($pdo->inTransaction()) {
                    $pdo->commit();
                }    
        }
         
    } catch (Throwable $e) {
        $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Failed to update device in FusionPBX']);
        exit;
    }
    $lines = fetch_device_lines_for_ui($pdo, $domainUuid, $deviceUuid);

    if (ob_get_level()) {
        ob_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(200);
    $modelInfo = resolve_device_model_from_db($device['device_vendor'], $device['device_model'], $device['device_template']);
    $comboKeys = fetch_device_combo_keys($pdo, $domainUuid, $device['device_uuid']); //
    $featureKeys = fetch_device_feature_keys($pdo, $domainUuid, $device['device_uuid']); //

    echo json_encode([
        'status' => 'success',
        //           'generated' => $generated,
        'data' => [
            'mac_address' => $macClean,
            'brand' => $modelInfo['brand'],
            'family' => $modelInfo['family'],
            'model' => $modelInfo['model'],
            'enabled' => $enabled,
            'settings' => ['lines' => $lines, "combo_keys" => $comboKeys, "feature_keys" => $featureKeys],
        ],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;

    /*
      if ($hasLinesPayload) {
      $pdo->prepare(
      'DELETE FROM public.v_device_lines
      WHERE domain_uuid = :domain_uuid AND device_uuid = :device_uuid'
      )->execute([
      ':domain_uuid' => $domainUuid,
      ':device_uuid' => $deviceUuid,
      ]);

      $insLine = $pdo->prepare(
      'INSERT INTO public.v_device_lines (
      device_line_uuid, domain_uuid, device_uuid,
      line_number, server_address, outbound_proxy,
      display_name, user_id, auth_id, password, enabled
      ) VALUES (
      gen_random_uuid(), :domain_uuid, :device_uuid,
      :line_number, :server_address, :outbound_proxy,
      :display_name, :user_id, :auth_id, :password, :enabled
      )'
      );

      foreach (array_values($payload['lines']) as $idx => $line) {
      if (!is_array($line)) {
      continue;
      }
      $sip = $line['sip'] ?? [];
      $insLine->execute([
      ':domain_uuid'    => $domainUuid,
      ':device_uuid'    => $deviceUuid,
      ':line_number'    => (int)($line['line_number'] ?? ($idx + 1)),
      ':server_address' => (string)($sip['realm'] ?? $line['server_address'] ?? ''),
      ':outbound_proxy' => (string)($line['outbound_proxy'] ?? ''),
      ':display_name'   => (string)($line['display_name'] ?? ''),
      ':user_id'        => (string)($sip['username'] ?? $line['user_id'] ?? ''),
      ':auth_id'        => (string)($sip['username'] ?? $line['auth_id'] ?? ''),
      ':password'       => (string)($sip['password'] ?? $line['password'] ?? ''),
      ':enabled'        => array_key_exists('enabled', $line) ? ((bool)$line['enabled'] ? 'true' : 'false') : 'true',
      ]);
      }
      }
     */

    // 2) Sincronizar teclas (v_device_keys) solo si el payload incluye provision.keys


    function build_fusion_template_from_model(string $brand, string $family, string $model): string {
        $parts = array_values(array_filter([$brand, $family, $model], static fn($v) => $v !== ''));
        return count($parts) >= 2 ? implode('/', $parts) : '';
    }

    function extract_allowed_device_settings(array $payload, string $brand, string $family, string $model): array {
        $out = [];

        // Audio (alineado con devicesMergeData -> settings.audio)
        $audio = $payload['settings']['audio'] ?? [];
        foreach (['scale', 'mic_pct', 'ringer_pct', 'handset_pct', 'speaker_pct'] as $key) {
            if (array_key_exists($key, $audio)) {
                $out[] = [
                    'category' => 'provision',
                    'subcategory' => 'audio_' . $key,
                    'name' => 'text',
                    'value' => $audio[$key],
                ];
            }
        }

        // Codecs de audio si vienen en el payload
        $audioCodecs = $payload['media']['audio']['codecs'] ?? null;
        if (is_array($audioCodecs)) {
            $out[] = [
                'category' => 'provision',
                'subcategory' => 'audio_codecs',
                'name' => 'array',
                'value' => json_encode(array_values($audioCodecs), JSON_UNESCAPED_SLASHES),
            ];
        }
    }

    // Si tienes un cargador de providers.json en PHP, filtra aquí por capacidades del modelo
    // (p. ej. si el modelo no soporta video o teclas extra, omítelas antes de insertar)
    // return $out . "\r\n";
    echo json_encode([
        'status' => 'success',
        $rawBody
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
