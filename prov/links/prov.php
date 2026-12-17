<?php
header("X-Content-Type-Options: nosniff");
$ua_yl = explode(" ",$_SERVER['HTTP_USER_AGENT']);
$ua_mac_raw = $ua_yl[3];
$ua_mac = strtolower(preg_replace('/[^a-fA-F0-9]/','',$ua_mac_raw));
// -------------------------------------------------------------------
// 1. Obtener y Normalizar la MAC Address
// -------------------------------------------------------------------
$mac_raw = $_GET['mac'] ?? '';
$mac = strtolower(preg_replace('/[^a-fA-F0-9]/', '', $mac_raw)) ;
if (strlen($mac) !== 12) {
    http_response_code(400);
    echo "MAC invalida";
    exit;
}

if ($ua_yl[0] == 'Yealink' && strlen($ua_mac) !== 12) {
    http_response_code(400);
    echo "MAC invalida";
    exit;
}




// -------------------------------------------------------------------
// 2. Construir la URL Larga Absoluta del Endpoint
// -------------------------------------------------------------------
$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443) ? "https://" : "http://";
$host = $_SERVER['HTTP_HOST'];
$uri = $_SERVER['REQUEST_URI'];
//$final_long_url = $protocol . $host . $uri;

// -------------------------------------------------------------------
// 3. Consultar la Base de Datos (Ejemplo FusionPBX / PostgreSQL)
// -------------------------------------------------------------------
$db_host = "prov-fusion.lxd";
$db_name = "fusionpbx";
$db_user = "fusionpbx";
$db_pass = "f55QjnP9RCdFxD7fHx5r8kBZ0";

try {
    $pdo = new PDO("pgsql:host=$db_host;dbname=$db_name", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);

    // Búsqueda del dispositivo registrado por MAC en FusionPBX
    $stmt = $pdo->prepare("
        SELECT d.device_address ,
               d.domain_uuid
        FROM v_devices d
        WHERE LOWER(REPLACE(REPLACE(d.device_address, ':', ''), '-', '')) = :mac
        LIMIT 1
    ");
    if(isset($ua_yl[3])){
    $stmt->execute(['mac' => $ua_mac]);

    } else {
	    $stmt->execute(['mac' => $mac]);
	}
    $account = $stmt->fetch();
    if (!$account) {
        http_response_code(404);
        echo "Dispositivo no registrado en el aprovisionador";
        exit;
    }
$sip_domain_uuid   = $account['domain_uuid'];

    $stmt_cnf = $pdo->prepare("
        SELECT s.domain_setting_value
        FROM v_domain_settings s
        WHERE s.domain_setting_subcategory = 'yealink_provision_url' AND  s.domain_uuid = :domain_uuid
        LIMIT 1
    ");
    $stmt_cnf->execute(['domain_uuid' => $sip_domain_uuid]);
    $domain_settings = $stmt_cnf->fetch();

    $config_path = $domain_settings['domain_setting_value'];


} catch (PDOException $e) {
    http_response_code(500);
    echo "Error de conexion a la base de datos";
    exit;
}

$final_long_url = $config_path ;

$gs_long_url = str_replace(array('http://','https://'), '', $final_long_url);


// -------------------------------------------------------------------
// 4. Detección de Marca por OUI (MAC Address Prefix)
// -------------------------------------------------------------------
$oui = substr($mac, 0, 6);

$brand = 'unknown';

// OUIs comunes de Grandstream
if (in_array($oui, ['000b82', '001b82', '002b82', '000b83', 'c074ad'])) {
    $brand = 'grandstream';
}
// OUIs comunes de Yealink
elseif (in_array($oui, ['001565', '805e0c', 'e434d7', '805ec0', '249ad8'])) {
    $brand = 'yealink';
}
// OUIs comunes de Fanvil
elseif (in_array($oui, ['00a0a5', '0c383e', '802e8d', '00234a'])) {
    $brand = 'fanvil';
}
// OUIs comunes de Fanvil
elseif (in_array($oui, ['c0c1C0','cc5a53'])) {
    $brand = 'cisco_spa';
}

// Si la base de datos ya especifica la marca, la tomamos como prioridad
if (!empty($account['device_vendor'])) {
    $brand = strtolower($account['device_vendor']);
}

if (stristr($mac_raw, 'y') !== false) {
    // Retorna la configuración base o parámetros globales para la marca/modelo
    ?>
#!version:1.0.0.1
security.trust_certificates = 0
<?php echo  "auto_provision.server.url=" . $final_long_url ; ?>
    <?php
    exit;
}
        echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";

// -------------------------------------------------------------------
// 5. Renderizado por Marca
// -------------------------------------------------------------------
header("Content-Type: application/xml; charset=utf-8");

switch ($brand) {

    // ---------------------------------------------------------------
    // GRANDSTREAM (Estructura XML gs_provision)
    // ---------------------------------------------------------------
    case 'grandstream':
    echo '<?xml version="1.0" encoding="UTF-8" ?>' . "\r\n";
    echo '<gs_provision version="1">' . "\r\n";
    echo '<config version="1">' . "\r\n";
        ?>
    <P212>2</P212>
    <P237>=<?php echo $gs_long_url; ?></P237>
    </config>
</gs_provision>
        <?php
        break;

    // ---------------------------------------------------------------
    // YEALINK (Sintaxis XML de configuración Yealink)
    // ---------------------------------------------------------------
    case 'yealink':

        ?>
<root_element>
  <mac><?php echo htmlspecialchars($mac); ?></mac>
  <config_url><?php echo htmlspecialchars($final_long_url); ?></config_url>
  <auto_provision>
    <server_url><?php echo htmlspecialchars($final_long_url); ?></server_url>
  </auto_provision>
</root_element>
        <?php
        break;

    // ---------------------------------------------------------------
    // FANVIL (Sintaxis XML compatible con Fanvil Auto-Provision)
    // ---------------------------------------------------------------
    case 'fanvil':
        echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        ?>
<phone-config>
  <mac><?php echo htmlspecialchars($mac); ?></mac>
  <config_url><?php echo htmlspecialchars($final_long_url); ?></config_url>
  <SIP_LINE_CONFIG>
    <lineindex_1>
      <Register_Addr><?php echo htmlspecialchars($sip_server); ?></Register_Addr>
      <Register_Port>5060</Register_Port>
      <Register_User><?php echo htmlspecialchars($extension); ?></Register_User>
      <Register_Pswd><?php echo htmlspecialchars($sip_password); ?></Register_Pswd>
      <Enable>1</Enable>
    </lineindex_1>
  </SIP_LINE_CONFIG>
  <AUTO_CONFIG>
    <Auto_Pnp_Enable>1</Auto_Pnp_Enable>
    <Config_Server_Path><?php echo htmlspecialchars($final_long_url); ?></Config_Server_Path>
  </AUTO_CONFIG>
</phone-config>
        <?php
        break;
case 'cisco_spa':
    header('Content-Type: application/xml; charset=utf-8');

    ?>
<flat-profile>
<Provision_Enable>Yes</Provision_Enable>
<Router_Mode>1</Router_Mode>
<Profile_Rule><?php echo htmlspecialchars($final_long_url . '$MA.xml', ENT_XML1, 'UTF-8'); ?></Profile_Rule>
<Resync_Periodic>3600</Resync_Periodic>
<Resync_On_Reset>Yes</Resync_On_Reset>
<HTTP_Server_Cert_Verify>No</HTTP_Server_Cert_Verify>
</flat-profile>
    <?php
    break;
    default:
        http_response_code(400);
        echo "Marca no soportada";
        break;
}
