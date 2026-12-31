<?php
declare(strict_types=1);
session_start();

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$config = [
  'host' => getenv('DB_HOST') ?: '127.0.0.1',
  'port' => getenv('DB_PORT') ?: '3306',
  'name' => getenv('DB_NAME') ?: 'abb_solution',
  'user' => getenv('DB_USER') ?: 'root',
  'pass' => getenv('DB_PASS') ?: '',
];

function json_response(int $status, array $body): void {
  http_response_code($status);
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode($body, JSON_UNESCAPED_UNICODE);
  exit;
}

function uuid(): string {
  $bytes = random_bytes(16);
  $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
  $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
  $hex = bin2hex($bytes);
  return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
}

function resend_configured(): bool {
  return trim((string)getenv('RESEND_API_KEY')) !== '' && trim((string)getenv('EMAIL_FROM')) !== '';
}

function send_resend_email(array $message): ?string {
  $apiKey = trim((string)getenv('RESEND_API_KEY'));
  $from = trim((string)getenv('EMAIL_FROM'));
  if ($apiKey === '' || $from === '') throw new RuntimeException('Resend n’est pas configuré.');
  $message['from'] = $from;
  $payload = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  if ($payload === false) throw new RuntimeException('Impossible de préparer le courriel.');

  $curl = curl_init('https://api.resend.com/emails');
  if ($curl === false) throw new RuntimeException('Impossible d’initialiser le service de courriel.');
  curl_setopt_array($curl, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json'],
    CURLOPT_POSTFIELDS => $payload,
  ]);
  $response = curl_exec($curl);
  $curlError = curl_error($curl);
  $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
  curl_close($curl);
  if ($response === false || $status < 200 || $status >= 300) {
    error_log('[email] Resend request failed: HTTP ' . $status . ($curlError !== '' ? ' ' . $curlError : ''));
    throw new RuntimeException('L’envoi du courriel a échoué. Vérifiez la configuration Resend.');
  }
  $result = json_decode($response, true);
  return is_array($result) && isset($result['id']) ? (string)$result['id'] : null;
}

function email_html(string $text): string {
  return '<div style="font-family:Segoe UI,Arial,sans-serif;white-space:pre-wrap">' . nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')) . '</div>';
}

function remove_request_uploads(array $paths): array {
  $root = realpath(dirname(__DIR__) . '/uploads/requests');
  if ($root === false) return [];
  $rootPrefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
  $errors = [];
  foreach ($paths as $relative) {
    $relative = str_replace('\\', '/', (string)$relative);
    if (!preg_match('#^uploads/requests/[0-9a-f-]{36}/[0-9a-f-]{36}_[A-Za-z0-9_.-]+$#i', $relative)) {
      $errors[] = $relative;
      continue;
    }
    $candidate = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $resolved = realpath($candidate);
    if ($resolved === false) continue;
    if (strncasecmp($resolved, $rootPrefix, strlen($rootPrefix)) !== 0 || !is_file($resolved) || !@unlink($resolved)) {
      $errors[] = $relative;
    }
  }
  return $errors;
}

try {
  $dsn = "mysql:host={$config['host']};port={$config['port']};dbname={$config['name']};charset=utf8mb4";
  $pdo = new PDO($dsn, $config['user'], $config['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);
} catch (Throwable $e) {
  json_response(503, ['ok'=>false,'code'=>'config','message'=>'Base MySQL indisponible. Vérifiez XAMPP et la configuration.']);
}

$path = str_replace('\\','/', (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$apiPath = '/' . trim($path, '/');

function require_admin(PDO $pdo): ?array {
  if (empty($_SESSION['admin_id'])) return null;
  $stmt = $pdo->prepare('SELECT id,email,role FROM profiles WHERE id=? AND role=\'admin\'');
  $stmt->execute([$_SESSION['admin_id']]);
  $user = $stmt->fetch();
  return $user ?: null;
}

function ensure_admin_recovery_tables(PDO $pdo): void {
  $pdo->exec("CREATE TABLE IF NOT EXISTS admin_password_resets (
    token_hash CHAR(64) NOT NULL PRIMARY KEY,
    admin_id CHAR(36) NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT admin_password_resets_admin_fk FOREIGN KEY (admin_id) REFERENCES profiles(id) ON DELETE CASCADE
  ) ENGINE=InnoDB");
  $pdo->exec("CREATE TABLE IF NOT EXISTS admin_password_reset_rate_limits (
    ip_hash CHAR(64) NOT NULL PRIMARY KEY,
    window_started_at DATETIME NOT NULL,
    hits SMALLINT UNSIGNED NOT NULL DEFAULT 0
  ) ENGINE=InnoDB");
}

function send_admin_recovery_email(string $recipient, string $resetUrl): void {
  $site = rtrim(trim((string)getenv('SITE_URL')), '/');
  $siteParts = $site !== '' ? parse_url($site) : false;
  if (!resend_configured() || !$siteParts || !in_array($siteParts['scheme'] ?? '', ['http','https'], true) || empty($siteParts['host'])) {
    throw new RuntimeException('La récupération par e-mail n’est pas configurée.');
  }

  $text = "Une demande de réinitialisation du mot de passe administrateur a été effectuée.\n\nOuvrez ce lien dans l’heure pour choisir un nouveau mot de passe :\n$resetUrl\n\nSi vous n’êtes pas à l’origine de cette demande, ignorez ce message.";
  send_resend_email([
    'to' => [$recipient],
    'subject' => 'Réinitialisation du mot de passe administrateur – ABB SOLUTION',
    'text' => $text,
    'html' => '<p>Une demande de réinitialisation du mot de passe administrateur a été effectuée.</p><p><a href="' . htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8') . '">Choisir un nouveau mot de passe</a></p><p>Ce lien expire dans une heure. Si vous n’êtes pas à l’origine de cette demande, ignorez ce message.</p>',
  ]);
}

if ($apiPath === '/api/contact' || $apiPath === '/api/contact.php') {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(405, ['ok'=>false,'code'=>'method','message'=>'Méthode non autorisée.']);

  $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
  $ipHash = hash('sha256', $ip);
  $limit = $pdo->prepare('SELECT window_started_at,hits FROM submission_rate_limits WHERE ip_hash=?');
  $limit->execute([$ipHash]);
  $row = $limit->fetch();
  $now = new DateTimeImmutable();
  $hits = 1;
  if ($row) {
    $start = new DateTimeImmutable($row['window_started_at']);
    if ($now->getTimestamp() - $start->getTimestamp() >= 600) {
      $hits = 1;
    } else {
      $hits = ((int)$row['hits']) + 1;
    }
  }
  if ($hits > 5) json_response(429, ['ok'=>false,'code'=>'rate','message'=>'Trop de demandes. Réessayez dans quelques minutes.']);
  $pdo->prepare('INSERT INTO submission_rate_limits(ip_hash,window_started_at,hits) VALUES(?,?,?) ON DUPLICATE KEY UPDATE window_started_at=IF(TIMESTAMPDIFF(MINUTE,window_started_at,NOW())>=10,NOW(),window_started_at),hits=IF(TIMESTAMPDIFF(MINUTE,window_started_at,NOW())>=10,1,hits+1)')
      ->execute([$ipHash, $now->format('Y-m-d H:i:s'), $hits]);

  $name = trim((string)($_POST['name'] ?? ''));
  $company = trim((string)($_POST['company'] ?? ''));
  $email = strtolower(trim((string)($_POST['email'] ?? '')));
  $phone = trim((string)($_POST['phone'] ?? ''));
  $type = trim((string)($_POST['type'] ?? ''));
  $delay = trim((string)($_POST['delay'] ?? ''));
  $description = trim((string)($_POST['message'] ?? ''));
  $language = in_array($_POST['lang'] ?? '', ['fr','en','ar'], true) ? $_POST['lang'] : 'fr';
  $submissionKey = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', (string)($_POST['rid'] ?? '')) ? strtolower($_POST['rid']) : null;

  if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $type === '' || $description === '') {
    json_response(400, ['ok'=>false,'code'=>'validation','message'=>'Veuillez renseigner les champs obligatoires.']);
  }

  $pdo->beginTransaction();
  try {
    if ($submissionKey) {
      $dup = $pdo->prepare('SELECT r.reference FROM requests r JOIN clients c ON c.id=r.client_id WHERE r.submission_key=? AND c.email_norm=? LIMIT 1');
      $dup->execute([$submissionKey, $email]);
      $existing = $dup->fetchColumn();
      if ($existing) {
        $pdo->commit();
        json_response(200, ['ok'=>true,'saved'=>true,'duplicate'=>true,'reference'=>$existing,'emailSent'=>false]);
      }
    }

    $clientId = uuid();
    $client = $pdo->prepare('SELECT id FROM clients WHERE email_norm=?');
    $client->execute([$email]);
    $foundClient = $client->fetchColumn();
    if ($foundClient) {
      $clientId = (string)$foundClient;
      $pdo->prepare('UPDATE clients SET name=?,company=?,phone=? WHERE id=?')->execute([$name,$company ?: null,$phone ?: null,$clientId]);
    } else {
      $pdo->prepare('INSERT INTO clients(id,name,company,email,phone) VALUES(?,?,?,?,?)')->execute([$clientId,$name,$company ?: null,$email,$phone ?: null]);
    }

    $requestId = uuid();
    $year = date('Y');
    $pdo->prepare('SELECT MAX(CAST(SUBSTRING_INDEX(reference,\'-\',-1) AS UNSIGNED)) FROM requests WHERE reference LIKE ?')->execute(["ABB-$year-%"]);
    $sequence = ((int)$pdo->query("SELECT COUNT(*) FROM requests WHERE reference LIKE 'ABB-$year-%'")->fetchColumn()) + 1;
    $reference = 'ABB-'.$year.'-'.str_pad((string)$sequence,5,'0',STR_PAD_LEFT);

    $stmt = $pdo->prepare('INSERT INTO requests(id,reference,submission_key,client_id,project_type,desired_delay,description,language) VALUES(?,?,?,?,?,?,?,?)');
    $stmt->execute([$requestId,$reference,$submissionKey,$clientId,$type,$delay ?: null,$description,$language]);

    $allowed = ['pdf','doc','docx','xls','xlsx','jpg','jpeg','png','dwg','dxf','zip','elk','edz','zw1'];
    $total = 0;
    $uploadDir = dirname(__DIR__).'/uploads/requests/'.$requestId;
    if (!empty($_FILES['files']['name'][0]) || !empty($_FILES['files']['name'])) {
      $names = is_array($_FILES['files']['name']) ? $_FILES['files']['name'] : [$_FILES['files']['name']];
      $tmpNames = is_array($_FILES['files']['tmp_name']) ? $_FILES['files']['tmp_name'] : [$_FILES['files']['tmp_name']];
      $sizes = is_array($_FILES['files']['size']) ? $_FILES['files']['size'] : [$_FILES['files']['size']];
      $types = is_array($_FILES['files']['type']) ? $_FILES['files']['type'] : [$_FILES['files']['type']];
      if (count($names) > 10) throw new RuntimeException('Nombre de fichiers dépassé.');
      mkdir($uploadDir, 0775, true);
      foreach ($names as $i=>$original) {
        $size = (int)$sizes[$i]; $total += $size;
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        if (!in_array($ext,$allowed,true) || $size < 1 || $total > 4000000) throw new RuntimeException('Fichier invalide ou trop volumineux.');
        $fileId = uuid();
        $storedName = $fileId.'_'.preg_replace('/[^A-Za-z0-9_.-]/','_',basename($original));
        $storagePath = 'uploads/requests/'.$requestId.'/'.$storedName;
        if (!move_uploaded_file($tmpNames[$i], dirname(__DIR__).'/'.$storagePath)) throw new RuntimeException('Impossible d’enregistrer le fichier.');
        $pdo->prepare('INSERT INTO request_files(id,request_id,original_name,storage_path,content_type,size_bytes) VALUES(?,?,?,?,?,?)')
            ->execute([$fileId,$requestId,$original,$storagePath,(string)$types[$i],$size]);
      }
    }

    $historyId = uuid();
    $activityId = uuid();
    $pdo->prepare('INSERT INTO request_history(id,request_id,event_type,new_status,details) VALUES(?,?,?,?,?)')
        ->execute([$historyId,$requestId,'request_received','new',json_encode(['reference'=>$reference],JSON_UNESCAPED_UNICODE)]);
    $pdo->prepare('INSERT INTO activity_logs(id,request_id,action,details) VALUES(?,?,?,?)')
        ->execute([$activityId,$requestId,'request_received',json_encode(['reference'=>$reference],JSON_UNESCAPED_UNICODE)]);
    $pdo->commit();
  } catch (Throwable $e) {
    try {
      if ($pdo->inTransaction()) $pdo->rollBack();
    } catch (Throwable $rollbackError) {
      error_log('[contact] Transaction rollback failed: '.$rollbackError->getMessage());
    }
    json_response(400, ['ok'=>false,'code'=>'submission','message'=>$e->getMessage()]);
  }
  $adminEmailSent = false;
  if (resend_configured()) {
    $adminRecipient = trim((string)(getenv('EMAIL_TO') ?: 'abbsolution.contact@gmail.com'));
    if ($adminRecipient !== '' && filter_var($adminRecipient, FILTER_VALIDATE_EMAIL)) {
      $receivedAt = (new DateTimeImmutable('now', new DateTimeZone('Africa/Tunis')))->format('d/m/Y H:i');
      $adminText = "Nouvelle demande ABB SOLUTION\nRéférence : $reference\nNom : $name\nE-mail : $email\nTéléphone : " . ($phone ?: '—') . "\nSociété : " . ($company ?: '—') . "\nType de projet : $type\nDélai : " . ($delay ?: 'Non précisé') . "\nReçue le : $receivedAt (heure de Tunis)\n\n$description";
      try {
        send_resend_email([
          'to' => [$adminRecipient],
          'reply_to' => $email,
          'subject' => "Nouvelle demande $reference – ABB SOLUTION",
          'text' => $adminText,
          'html' => email_html($adminText),
        ]);
        $adminEmailSent = true;
      } catch (Throwable $e) {
        error_log('[contact] Admin notification email failed: ' . $e->getMessage());
      }
    } elseif ($adminRecipient !== '') {
      error_log('[contact] EMAIL_TO is not a valid email address.');
    }

    $clientText = "Bonjour $name,\n\nNous avons bien reçu votre demande $reference. Notre équipe l’examinera et reviendra vers vous.\n\nABB SOLUTION";
    try {
      send_resend_email([
        'to' => [$email],
        'subject' => "Confirmation de réception $reference – ABB SOLUTION",
        'text' => $clientText,
        'html' => email_html($clientText),
      ]);
    } catch (Throwable $e) {
      error_log('[contact] Client confirmation email failed: ' . $e->getMessage());
    }
  }
  json_response(200, ['ok'=>true,'saved'=>true,'duplicate'=>false,'reference'=>$reference,'emailSent'=>$adminEmailSent]);
}

if ($apiPath === '/api/admin/auth' || $apiPath === '/api/admin/auth.php') {
  $action = $_GET['action'] ?? '';
  if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $user = require_admin($pdo);
    json_response(200, ['ok'=>true,'authenticated'=>(bool)$user,'user'=>$user]);
  }
  $input = json_decode(file_get_contents('php://input'), true);
  if (!is_array($input)) $input = [];

  if ($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim((string)($input['email'] ?? '')));
    $password = (string)($input['password'] ?? '');
    $stmt = $pdo->prepare('SELECT id,email,password_hash,role FROM profiles WHERE email=?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    if (!$user || $user['role'] !== 'admin' || !$user['password_hash'] || !password_verify($password, $user['password_hash'])) {
      json_response(401, ['ok'=>false,'code'=>'auth','message'=>'Identifiants incorrects.']);
    }
    session_regenerate_id(true);
    $_SESSION['admin_id'] = $user['id'];
    json_response(200, ['ok'=>true,'authenticated'=>true,'user'=>['id'=>$user['id'],'email'=>$user['email'],'role'=>'admin']]);
  }
  if ($action === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
      $params = session_get_cookie_params();
      setcookie(session_name(), '', time()-42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    json_response(200, ['ok'=>true]);
  }
  if ($action === 'recover' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
      ensure_admin_recovery_tables($pdo);
      $apiKey = trim((string)getenv('RESEND_API_KEY'));
      $from = trim((string)getenv('EMAIL_FROM'));
      $site = trim((string)getenv('SITE_URL'));
      if ($apiKey === '' || $from === '' || $site === '') {
        json_response(503, ['ok'=>false,'code'=>'email_config','message'=>'La récupération par e-mail n’est pas configurée. Configurez Resend puis redémarrez le serveur.']);
      }

      $email = strtolower(trim((string)($input['email'] ?? '')));
      if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_response(400, ['ok'=>false,'code'=>'email','message'=>'Adresse e-mail invalide.']);
      }

      $ipHash = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
      $pdo->beginTransaction();
      $pdo->prepare('INSERT IGNORE INTO admin_password_reset_rate_limits(ip_hash,window_started_at,hits) VALUES(?,NOW(),0)')->execute([$ipHash]);
      $limit = $pdo->prepare('SELECT window_started_at,hits FROM admin_password_reset_rate_limits WHERE ip_hash=? FOR UPDATE');
      $limit->execute([$ipHash]);
      $rate = $limit->fetch();
      $windowStart = new DateTimeImmutable($rate['window_started_at']);
      if ((new DateTimeImmutable())->getTimestamp() - $windowStart->getTimestamp() >= 900) {
        $pdo->prepare('UPDATE admin_password_reset_rate_limits SET window_started_at=NOW(),hits=1 WHERE ip_hash=?')->execute([$ipHash]);
      } elseif ((int)$rate['hits'] >= 3) {
        $pdo->rollBack();
        json_response(429, ['ok'=>false,'code'=>'rate','message'=>'Trop de demandes. Réessayez dans quelques minutes.']);
      } else {
        $pdo->prepare('UPDATE admin_password_reset_rate_limits SET hits=hits+1 WHERE ip_hash=?')->execute([$ipHash]);
      }
      $pdo->commit();

      $stmt = $pdo->prepare("SELECT id,email FROM profiles WHERE LOWER(email)=? AND role='admin' LIMIT 1");
      $stmt->execute([$email]);
      $admin = $stmt->fetch();
      if ($admin) {
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $pdo->prepare('DELETE FROM admin_password_resets WHERE admin_id=?')->execute([$admin['id']]);
        $pdo->prepare('INSERT INTO admin_password_resets(token_hash,admin_id,expires_at) VALUES(?,?,DATE_ADD(NOW(),INTERVAL 1 HOUR))')->execute([$tokenHash,$admin['id']]);
        $siteUrl = rtrim($site, '/');
        try {
          send_admin_recovery_email($admin['email'], $siteUrl . '/admin.html?reset_token=' . rawurlencode($token));
        } catch (Throwable $e) {
          $pdo->prepare('DELETE FROM admin_password_resets WHERE token_hash=?')->execute([$tokenHash]);
          error_log('[admin-recovery] ' . $e->getMessage());
          json_response(503, ['ok'=>false,'code'=>'email_service','message'=>'L’envoi du courriel a échoué. Vérifiez la clé Resend et l’adresse d’expédition configurées.']);
        }
      }
      json_response(200, ['ok'=>true,'message'=>'Si cette adresse correspond à un compte administrateur, un lien de réinitialisation lui a été envoyé.']);
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      error_log('[admin-recovery] Could not process recovery request: ' . $e->getMessage());
      json_response(503, ['ok'=>false,'code'=>'recovery_service','message'=>'Le service de récupération est temporairement indisponible.']);
    }
  }
  if ($action === 'password' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = trim((string)($input['reset_token'] ?? ''));
    $password = (string)($input['password'] ?? '');
    if ($token === '' || strlen($token) !== 64 || !ctype_xdigit($token) || strlen($password) < 12 || strlen($password) > 200) {
      json_response(400, ['ok'=>false,'code'=>'password','message'=>'Le lien est invalide ou expiré, ou le mot de passe ne respecte pas les critères requis (12 caractères minimum).']);
    }
    try {
      ensure_admin_recovery_tables($pdo);
      $pdo->beginTransaction();
      $stmt = $pdo->prepare('SELECT admin_id FROM admin_password_resets WHERE token_hash=? AND expires_at>NOW() FOR UPDATE');
      $stmt->execute([hash('sha256', $token)]);
      $adminId = $stmt->fetchColumn();
      if (!$adminId) {
        $pdo->rollBack();
        json_response(400, ['ok'=>false,'code'=>'reset_token','message'=>'Le lien de réinitialisation est invalide ou a expiré. Demandez-en un nouveau.']);
      }
      $pdo->prepare("UPDATE profiles SET password_hash=? WHERE id=? AND role='admin'")->execute([password_hash($password, PASSWORD_DEFAULT),$adminId]);
      $pdo->prepare('DELETE FROM admin_password_resets WHERE admin_id=?')->execute([$adminId]);
      $pdo->commit();
      json_response(200, ['ok'=>true]);
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      error_log('[admin-recovery] Could not reset password: ' . $e->getMessage());
      json_response(503, ['ok'=>false,'code'=>'recovery_service','message'=>'Le service de récupération est temporairement indisponible.']);
    }
  }
  json_response(404, ['ok'=>false,'code'=>'not_found','message'=>'Action inconnue.']);
}

$admin = require_admin($pdo);
if (str_starts_with($apiPath, '/api/admin/')) {
  if (!$admin) json_response(401, ['ok'=>false,'code'=>'auth','message'=>'Authentification administrateur requise.']);
}

if ($apiPath === '/api/admin/stats') {
  if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_response(405, ['ok'=>false,'code'=>'method','message'=>'Méthode non autorisée.']);
  $statuses = [];
  $statusNames = ['new','analyzing','info_requested','studying','quote_sent','awaiting_approval','accepted','in_progress','completed','rejected','archived'];
  foreach ($statusNames as $status) {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM requests WHERE status=?');
    $stmt->execute([$status]);
    $statuses[$status] = (int)$stmt->fetchColumn();
  }
  $total = (int)$pdo->query('SELECT COUNT(*) FROM requests')->fetchColumn();
  $monthly = [];
  for ($i=11;$i>=0;$i--) {
    $month = date('Y-m-01', strtotime("-$i months"));
    $next = date('Y-m-01', strtotime($month.' +1 month'));
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM requests WHERE created_at>=? AND created_at<?');
    $stmt->execute([$month,$next]);
    $monthly[] = ['month'=>$month,'count'=>(int)$stmt->fetchColumn()];
  }
  $types = $pdo->query('SELECT project_type AS `type`,COUNT(*) AS count FROM requests GROUP BY project_type ORDER BY count DESC')->fetchAll();
  $accepted = (int)$pdo->query("SELECT COUNT(*) FROM requests WHERE status IN ('accepted','in_progress','completed')")->fetchColumn();
  $activity = $pdo->query('SELECT a.id,a.action,a.details,a.created_at,r.reference,COALESCE(p.email,\'Système\') AS actor FROM activity_logs a LEFT JOIN requests r ON r.id=a.request_id LEFT JOIN profiles p ON p.id=a.actor_id ORDER BY a.created_at DESC LIMIT 12')->fetchAll();
  foreach ($activity as &$item) $item['details'] = json_decode((string)$item['details'],true) ?: [];
  json_response(200, ['ok'=>true,'stats'=>[
    'total'=>$total,'statuses'=>$statuses,'monthly'=>$monthly,'byType'=>$types,'accepted'=>$accepted,
    'conversionRate'=>$total ? round($accepted*100/$total,1) : 0,'activity'=>$activity
  ]]);
}

if (preg_match('#^/api/admin/requests(?:/(.+))?$#', $apiPath, $m)) {
  $tail = $m[1] ?? '';
  if ($_SERVER['REQUEST_METHOD'] === 'GET' && $tail === '') {
    $limit = min(100,max(1,(int)($_GET['limit'] ?? 50)));
    $offset = min(10000,max(0,(int)($_GET['offset'] ?? 0)));
    $where = ['1=1']; $params = [];
    if (!empty($_GET['q'])) { $term='%'.$_GET['q'].'%'; $where[]='(r.reference LIKE ? OR c.name LIKE ? OR c.company LIKE ? OR c.email LIKE ?)'; array_push($params,$term,$term,$term,$term); }
    if (array_key_exists('status',$_GET)) {
      $statusParam=$_GET['status'];
      $validStatuses=['new','analyzing','info_requested','studying','quote_sent','awaiting_approval','accepted','in_progress','completed','rejected','archived'];
      if (!is_string($statusParam) || $statusParam==='') json_response(400,['ok'=>false,'code'=>'status','message'=>'Filtre de statut invalide.']);
      $selectedStatuses=array_values(array_unique(explode(',',$statusParam)));
      if (count($selectedStatuses)>count($validStatuses) || array_diff($selectedStatuses,$validStatuses)) json_response(400,['ok'=>false,'code'=>'status','message'=>'Filtre de statut invalide.']);
      $where[]='r.status IN ('.implode(',',array_fill(0,count($selectedStatuses),'?')).')';
      array_push($params,...$selectedStatuses);
    }
    if (!empty($_GET['type'])) { $where[]='r.project_type=?'; $params[]=$_GET['type']; }
    if (!empty($_GET['from'])) { $where[]='r.created_at>=?'; $params[]=$_GET['from'].' 00:00:00'; }
    if (!empty($_GET['to'])) { $where[]='r.created_at<=?'; $params[]=$_GET['to'].' 23:59:59'; }
    $sort = ($_GET['sort'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
    $sql = 'SELECT r.*,JSON_OBJECT(\'name\',c.name,\'company\',c.company,\'email\',c.email,\'phone\',c.phone) AS clients FROM requests r JOIN clients c ON c.id=r.client_id WHERE '.implode(' AND',$where).' ORDER BY r.created_at '.$sort.' LIMIT '.$limit.' OFFSET '.$offset;
    $stmt=$pdo->prepare($sql); $stmt->execute($params); $items=$stmt->fetchAll();
    foreach ($items as &$item) {
      $item['clients']=json_decode((string)$item['clients'],true) ?: [];
      unset($item['client_id']);
    }
    json_response(200,['ok'=>true,'items'=>$items,'limit'=>$limit,'offset'=>$offset,'hasMore'=>count($items)===$limit]);
  }
  if ($_SERVER['REQUEST_METHOD'] === 'GET' && $tail === 'export') {
    $stmt=$pdo->query('SELECT r.*,c.name,c.company,c.email,c.phone FROM requests r JOIN clients c ON c.id=r.client_id ORDER BY r.created_at DESC');
    $header=['Référence','Statut','Type de projet','Délai','Date de réception','Client','Entreprise','E-mail','Téléphone','Description'];
    $labels=['new'=>'Nouvelle demande','analyzing'=>'En cours d’analyse','info_requested'=>'Informations demandées','studying'=>'Étude en cours','quote_sent'=>'Devis envoyé','awaiting_approval'=>'En attente de validation','accepted'=>'Projet accepté','in_progress'=>'Projet en réalisation','completed'=>'Projet terminé','rejected'=>'Demande refusée','archived'=>'Archivée'];
    $lines=[implode(';',$header)];
    while ($row=$stmt->fetch()) {
      $values=[$row['reference'],$labels[$row['status']]??$row['status'],$row['project_type'],$row['desired_delay'],$row['created_at'],$row['name'],$row['company'],$row['email'],$row['phone'],$row['description']];
      $lines[]=implode(';',array_map(fn($v)=>'"'.str_replace(['"',"\r","\n"],['""',' ',' '],(string)$v).'\"',$values));
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="abb-requests.csv"');
    echo "\xEF\xBB\xBF".implode("\r\n",$lines);
    exit;
  }
  if (preg_match('#^([0-9a-f-]+)/?$#i',$tail,$idMatch)) {
    $id=$idMatch[1];
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
      $stmt=$pdo->prepare('SELECT r.*,JSON_OBJECT(\'name\',c.name,\'company\',c.company,\'email\',c.email,\'phone\',c.phone) AS clients FROM requests r JOIN clients c ON c.id=r.client_id WHERE r.id=?');
      $stmt->execute([$id]); $item=$stmt->fetch();
      if (!$item) json_response(404,['ok'=>false,'code'=>'not_found','message'=>'Demande introuvable.']);
      $item['clients']=json_decode((string)$item['clients'],true) ?: [];
      $notes=$pdo->prepare('SELECT n.id,n.body,n.created_at,p.email AS author FROM request_notes n LEFT JOIN profiles p ON p.id=n.author_id WHERE n.request_id=? ORDER BY n.created_at DESC');
      $notes->execute([$id]); $item['notes']=$notes->fetchAll();
      $files=$pdo->prepare('SELECT id,original_name,size_bytes,content_type,created_at FROM request_files WHERE request_id=? ORDER BY created_at DESC');
      $files->execute([$id]); $item['request_files']=$files->fetchAll();
      $history=$pdo->prepare('SELECT event_type,old_status,new_status,details,created_at FROM request_history WHERE request_id=? ORDER BY created_at DESC');
      $history->execute([$id]); $item['history']=$history->fetchAll();
      json_response(200,['ok'=>true,'item'=>$item]);
    }
  }
  if (preg_match('#^([0-9a-f-]+)/status$#i',$tail,$idMatch) && $_SERVER['REQUEST_METHOD']==='PATCH') {
    $id=$idMatch[1]; $input=json_decode(file_get_contents('php://input'),true) ?: [];
    $status=(string)($input['status']??'');
    $allowed=['new','analyzing','info_requested','studying','quote_sent','awaiting_approval','accepted','in_progress','completed','rejected','archived'];
    if (!in_array($status,$allowed,true)) json_response(400,['ok'=>false,'code'=>'status','message'=>'Statut inconnu.']);
    $pdo->beginTransaction();
    $stmt=$pdo->prepare('SELECT status,reference FROM requests WHERE id=? FOR UPDATE'); $stmt->execute([$id]); $old=$stmt->fetch();
    if (!$old) { $pdo->rollBack(); json_response(404,['ok'=>false,'code'=>'not_found','message'=>'Demande introuvable.']); }
    $changed=$old['status']!==$status;
    $pdo->prepare("UPDATE requests SET status=?,archived_at=? WHERE id=?")->execute([$status,$status==='archived'?date('Y-m-d H:i:s'):null,$id]);
    if ($changed) {
      $pdo->prepare('INSERT INTO request_history(id,request_id,actor_id,event_type,old_status,new_status,details) VALUES(?,?,?,?,?,?,?)')->execute([uuid(),$id,$admin['id'],'status_changed',$old['status'],$status,json_encode(['from'=>$old['status'],'to'=>$status],JSON_UNESCAPED_UNICODE)]);
      $pdo->prepare('INSERT INTO activity_logs(id,actor_id,request_id,action,details) VALUES(?,?,?,?,?)')->execute([uuid(),$admin['id'],$id,'status_changed',json_encode(['from'=>$old['status'],'to'=>$status],JSON_UNESCAPED_UNICODE)]);
    }
    $pdo->commit();
    $clientNotified = false;
    if ($changed && resend_configured() && getenv('NOTIFY_CLIENT_STATUS') === 'true') {
      try {
        $clientQuery = $pdo->prepare('SELECT c.email,c.name FROM requests r JOIN clients c ON c.id=r.client_id WHERE r.id=?');
        $clientQuery->execute([$id]);
        $client = $clientQuery->fetch();
        if ($client) {
          $labels=['new'=>'Nouvelle demande','analyzing'=>'En cours d’analyse','info_requested'=>'Informations demandées','studying'=>'Étude en cours','quote_sent'=>'Devis envoyé','awaiting_approval'=>'En attente de validation','accepted'=>'Projet accepté','in_progress'=>'Projet en réalisation','completed'=>'Projet terminé','rejected'=>'Demande refusée','archived'=>'Archivée'];
          $statusText = $labels[$status] ?? $status;
          $mailText = "Bonjour {$client['name']},\n\nLe statut de votre demande {$old['reference']} est maintenant : $statusText.\n\nABB SOLUTION";
          send_resend_email([
            'to' => [$client['email']],
            'subject' => "Mise à jour de votre demande {$old['reference']} – ABB SOLUTION",
            'text' => $mailText,
            'html' => email_html($mailText),
          ]);
          $clientNotified = true;
        }
      } catch (Throwable $e) {
        error_log('[admin-status] Client notification email failed: ' . $e->getMessage());
      }
    }
    json_response(200,['ok'=>true,'item'=>['id'=>$id,'reference'=>$old['reference'],'status'=>$status,'changed'=>$changed,'clientNotified'=>$clientNotified]]);
  }
  if (preg_match('#^([0-9a-f-]+)/notes$#i',$tail,$idMatch) && $_SERVER['REQUEST_METHOD']==='POST') {
    $id=$idMatch[1]; $input=json_decode(file_get_contents('php://input'),true) ?: [];
    $body=trim((string)($input['body']??''));
    if ($body==='' || mb_strlen($body)>4000) json_response(400,['ok'=>false,'code'=>'note','message'=>'La note doit contenir de 1 à 4 000 caractères.']);
    $check=$pdo->prepare('SELECT id FROM requests WHERE id=?'); $check->execute([$id]);
    if (!$check->fetch()) json_response(404,['ok'=>false,'code'=>'not_found','message'=>'Demande introuvable.']);
    $noteId=uuid();
    $pdo->prepare('INSERT INTO request_notes(id,request_id,author_id,body) VALUES(?,?,?,?)')->execute([$noteId,$id,$admin['id'],$body]);
    $pdo->prepare('INSERT INTO request_history(id,request_id,actor_id,event_type,details) VALUES(?,?,?,?,?)')->execute([uuid(),$id,$admin['id'],'note_added',json_encode(['note_id'=>$noteId],JSON_UNESCAPED_UNICODE)]);
    $pdo->prepare('INSERT INTO activity_logs(id,actor_id,request_id,action,details) VALUES(?,?,?,?,?)')->execute([uuid(),$admin['id'],$id,'note_added',json_encode(['note_id'=>$noteId],JSON_UNESCAPED_UNICODE)]);
    json_response(201,['ok'=>true,'item'=>['id'=>$noteId,'body'=>$body,'author'=>$admin['email'],'created_at'=>date('Y-m-d H:i:s')]]);
  }
}

if (preg_match('#^/api/admin/clients/([0-9a-f-]{36})$#i', $apiPath, $clientMatch) && $_SERVER['REQUEST_METHOD'] === 'DELETE') {
  $clientId = strtolower($clientMatch[1]);
  try {
    $pdo->beginTransaction();
    $clientCheck = $pdo->prepare('SELECT id FROM clients WHERE id=? FOR UPDATE');
    $clientCheck->execute([$clientId]);
    if (!$clientCheck->fetch()) {
      $pdo->rollBack();
      json_response(404,['ok'=>false,'code'=>'not_found','message'=>'Client introuvable.']);
    }
    $fileQuery = $pdo->prepare('SELECT f.storage_path FROM request_files f JOIN requests r ON r.id=f.request_id WHERE r.client_id=?');
    $fileQuery->execute([$clientId]);
    $filePaths = $fileQuery->fetchAll(PDO::FETCH_COLUMN);
    $countQuery = $pdo->prepare('SELECT COUNT(*) FROM requests WHERE client_id=?');
    $countQuery->execute([$clientId]);
    $requestCount = (int)$countQuery->fetchColumn();

    $pdo->prepare('DELETE FROM notifications WHERE request_id IN (SELECT id FROM requests WHERE client_id=?)')->execute([$clientId]);
    $pdo->prepare('DELETE FROM activity_logs WHERE request_id IN (SELECT id FROM requests WHERE client_id=?)')->execute([$clientId]);
    $pdo->prepare('DELETE FROM request_history WHERE request_id IN (SELECT id FROM requests WHERE client_id=?)')->execute([$clientId]);
    $pdo->prepare('DELETE FROM requests WHERE client_id=?')->execute([$clientId]);
    $pdo->prepare('DELETE FROM clients WHERE id=?')->execute([$clientId]);
    $pdo->commit();
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[client-delete] Could not delete client and related records: ' . $e->getMessage());
    json_response(500,['ok'=>false,'code'=>'delete_failed','message'=>'La suppression du client et de ses données a échoué.']);
  }
  $fileErrors = remove_request_uploads($filePaths);
  if ($fileErrors) error_log('[client-delete] Could not remove ' . count($fileErrors) . ' uploaded file(s).');
  json_response(200,['ok'=>true,'deleted'=>true,'requestCount'=>$requestCount,'fileCleanupWarning'=>(bool)$fileErrors,'message'=>$fileErrors?'Le client et ses demandes ont été supprimés, mais certains fichiers n’ont pas pu être effacés du disque.':'Client et données associées supprimés.']);
}

if ($apiPath === '/api/admin/clients' && $_SERVER['REQUEST_METHOD'] === 'GET') {
  $term='%'.trim((string)($_GET['q']??'')).'%';
  $stmt=$pdo->prepare('SELECT c.*,COUNT(r.id) AS request_count FROM clients c LEFT JOIN requests r ON r.client_id=c.id WHERE c.name LIKE ? OR c.company LIKE ? OR c.email LIKE ? OR c.phone LIKE ? GROUP BY c.id ORDER BY c.updated_at DESC LIMIT 1000');
  $stmt->execute([$term,$term,$term,$term]); $clients=$stmt->fetchAll();
  foreach ($clients as &$client) {
    $req=$pdo->prepare('SELECT id,reference,status,created_at,project_type FROM requests WHERE client_id=?');
    $req->execute([$client['id']]); $client['requests']=$req->fetchAll();
  }
  json_response(200,['ok'=>true,'items'=>$clients]);
}

if ($apiPath === '/api/admin/files') {
  $rows=$pdo->query('SELECT f.*,JSON_OBJECT(\'reference\',r.reference,\'clients\',JSON_OBJECT(\'name\',c.name,\'email\',c.email)) AS requests FROM request_files f JOIN requests r ON r.id=f.request_id JOIN clients c ON c.id=r.client_id ORDER BY f.created_at DESC LIMIT 1000')->fetchAll();
  foreach ($rows as &$row) $row['requests']=json_decode((string)$row['requests'],true) ?: [];
  json_response(200,['ok'=>true,'items'=>$rows]);
}

if (preg_match('#^/api/admin/files/([0-9a-f-]+)$#i',$apiPath,$m)) {
  $stmt=$pdo->prepare('SELECT id,original_name,storage_path FROM request_files WHERE id=?'); $stmt->execute([$m[1]]);
  $file=$stmt->fetch();
  if (!$file) json_response(404,['ok'=>false,'code'=>'not_found','message'=>'Document introuvable.']);
  json_response(200,['ok'=>true,'url'=>'/api/admin/download.php?id='.rawurlencode($m[1]),'name'=>$file['original_name']]);
}

if ($apiPath === '/api/admin/settings') {
  $emailConfigured = resend_configured();
  json_response(200,['ok'=>true,'settings'=>[
    'mysql'=>true,'privateStorage'=>true,'email'=>$emailConfigured,
    'clientStatusNotifications'=>$emailConfigured && getenv('NOTIFY_CLIENT_STATUS') === 'true',
    'analytics'=>false
  ]]);
}

json_response(404,['ok'=>false,'code'=>'not_found','message'=>'Route introuvable.']);
