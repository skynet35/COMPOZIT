<?php
/* =========================================================================
   CompoZ'IT - Modification groupee de composants
   -------------------------------------------------------------------------
   Appele en AJAX depuis components.php (selection multiple).

   Ne modifie que les champs reellement fournis : un champ vide est ignore.
   Champs acceptes : manufacturer, package, category (id de sous-categorie),
   supplier_id, datasheet, image_path (ou fichier "image").
   ========================================================================= */

require_once 'session_init.php';
require_once 'config.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Non autorise']);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Methode non autorisee']);
    exit();
}

$owner = (int) $_SESSION['user_id'];

/* --- Identifiants selectionnes --- */
$ids = $_POST['ids'] ?? [];
if (!is_array($ids)) {
    $ids = [$ids];
}
$ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
    return $id > 0;
})));

if (empty($ids)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Aucun composant selectionne']);
    exit();
}

/* --- Champs a mettre a jour --- */
$fields   = [];
$params   = [];
$provided = [];

$textFields = ['manufacturer', 'package', 'datasheet'];
foreach ($textFields as $field) {
    if (isset($_POST[$field]) && trim((string) $_POST[$field]) !== '') {
        $fields[]        = $field . ' = ?';
        $params[]        = trim((string) $_POST[$field]);
        $provided[]      = $field;
    }
}

if (isset($_POST['category']) && (int) $_POST['category'] > 0) {
    $fields[]   = 'category = ?';
    $params[]   = (int) $_POST['category'];
    $provided[] = 'category';
}

if (isset($_POST['supplier_id']) && (int) $_POST['supplier_id'] > 0) {
    $fields[]   = 'supplier_id = ?';
    $params[]   = (int) $_POST['supplier_id'];
    $provided[] = 'supplier_id';
}

/* --- Image : fichier envoye, sinon chemin de la bibliotheque --- */
$imagePath = null;

if (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
    $uploadedFile = $_FILES['image'];
    $allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/svg+xml', 'image/webp'];

    if (!in_array($uploadedFile['type'], $allowedTypes, true)) {
        echo json_encode(['success' => false, 'error' => 'Type de fichier non autorise. Formats acceptes: JPG, PNG, GIF, SVG, WebP']);
        exit();
    }
    if ($uploadedFile['size'] > 5 * 1024 * 1024) {
        echo json_encode(['success' => false, 'error' => 'Le fichier est trop volumineux (max 5MB)']);
        exit();
    }

    if (!is_dir('img')) {
        mkdir('img', 0755, true);
    }

    $fileExtension = pathinfo($uploadedFile['name'], PATHINFO_EXTENSION);
    $fileName      = uniqid('img_') . '.' . $fileExtension;
    $imagePath     = 'img/' . $fileName;

    if (!move_uploaded_file($uploadedFile['tmp_name'], $imagePath)) {
        echo json_encode(['success' => false, 'error' => 'Erreur lors de la sauvegarde du fichier']);
        exit();
    }
} elseif (isset($_POST['image_path']) && trim((string) $_POST['image_path']) !== '') {
    $imagePath = trim((string) $_POST['image_path']);

    if (!(str_starts_with($imagePath, 'img/') && file_exists($imagePath))) {
        $imagePath = sanitizeExternalUrl($imagePath);
        if ($imagePath === '') {
            echo json_encode(['success' => false, 'error' => "Chemin d'image invalide"]);
            exit();
        }
    }
}

if ($imagePath !== null) {
    $fields[]   = 'image_path = ?';
    $params[]   = $imagePath;
    $provided[] = 'image_path';
} elseif (!empty($_POST['clear_image'])) {
    $fields[]   = 'image_path = ?';
    $params[]   = null;
    $provided[] = 'image_path';
}

if (empty($fields)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Aucune modification demandee']);
    exit();
}

/* --- Mise a jour --- */
try {
    $pdo = getConnection();

    $stmt = $pdo->prepare("SELECT id FROM data WHERE owner = ? AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
    $stmt->execute(array_merge([$owner], $ids));
    $ownedIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    if (empty($ownedIds)) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Aucun composant trouve']);
        exit();
    }

    $sql = "UPDATE data SET " . implode(', ', $fields)
         . " WHERE owner = ? AND id IN (" . implode(',', array_fill(0, count($ownedIds), '?')) . ")";

    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge($params, [$owner], $ownedIds));

    /* Enregistrer le fabricant pour qu'il apparaisse dans manufacturers.php. */
    if (in_array('manufacturer', $provided, true)) {
        try {
            $stmtManu = $pdo->prepare("INSERT IGNORE INTO manufacturers (name, owner) VALUES (?, ?)");
            $stmtManu->execute([trim((string) $_POST['manufacturer']), $owner]);
        } catch (PDOException $e) {
        }
    }

    echo json_encode([
        'success' => true,
        'updated' => $stmt->rowCount(),
        'fields'  => $provided,
    ]);
} catch (PDOException $e) {
    error_log('Erreur lors de la mise a jour groupee : ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Erreur de base de donnees']);
}
