<?php
// ============================================================
//  EduLycée — API Utilisateurs (réservé au directeur)
//  GET    /api/users.php               → liste
//  GET    /api/users.php?id=X          → un utilisateur
//  POST   /api/users.php               → créer
//  PUT    /api/users.php               → modifier
//  DELETE /api/users.php?id=X          → supprimer
// ============================================================
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') exit;
 
require_once 'config.php';
 
// Gestion des permissions selon la méthode
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    requireRole(['directeur', 'professeur']);
} else {
    requireRole('directeur');
}
 
$db     = getDB();
$method = $_SERVER['REQUEST_METHOD'];
 
// ─── GET (Récupération) ───────────────────────────────────────
if ($method === 'GET') {
    if (isset($_GET['id'])) {
        $stmt = $db->prepare("
            SELECT u.id, u.nom, u.prenom, u.username, u.role, u.email, u.telephone, u.date_naissance, u.actif,
                   e.id as eleve_id, e.numero_inscription, e.classe_id, c.nom as classe_nom
            FROM utilisateurs u
            LEFT JOIN eleves e ON e.utilisateur_id = u.id
            LEFT JOIN classes c ON c.id = e.classe_id
            WHERE u.id = ?
        ");
        $stmt->execute([(int)$_GET['id']]);
        $user = $stmt->fetch();
        if (!$user) jsonResponse(['error' => 'Utilisateur introuvable'], 404);
        jsonResponse($user);
    }
 
    $role     = $_GET['role']     ?? null;
    $classeId = isset($_GET['classe_id']) ? (int)$_GET['classe_id'] : null;
 
    $sql  = "SELECT u.id, u.nom, u.prenom, u.username, u.role, u.email, u.actif, u.created_at,
                    e.id as eleve_id, e.numero_inscription, e.classe_id, c.nom as classe_nom
             FROM utilisateurs u
             LEFT JOIN eleves e ON e.utilisateur_id = u.id
             LEFT JOIN classes c ON c.id = e.classe_id";
    $params = [];
    $where  = [];
 
    if ($role)     { $where[] = "u.role = ?";    $params[] = $role; }
    if ($classeId) { $where[] = "e.classe_id = ?"; $params[] = $classeId; }
    if ($where)    { $sql .= " WHERE " . implode(" AND ", $where); }
 
    $sql .= " ORDER BY u.nom";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    jsonResponse($stmt->fetchAll());
}
 
// ─── POST (Créer un professeur OU un élève) ───────────────────
// ─── POST (Créer) ─────────────────────────────────────────────
// ─── POST (Création par le Directeur) ─────────────────────────
if ($method === 'POST') {
    $d = json_decode(file_get_contents('php://input'), true);
    
    // ICI : On récupère ce que le directeur a tapé dans le champ "password"
    // Si le champ est vide, on met '123456' par défaut
    $password_choisi_par_directeur = !empty($d['password']) ? $d['password'] : '123456';
    
    // ON HACHE le mot de passe choisi pour que login.php puisse le lire
    $password_final = password_hash($password_choisi_par_directeur, PASSWORD_DEFAULT);
 
    $role = $d['role'] ?? '';
 
    if ($role === 'professeur' || $role === 'directeur') {
        $stmt = $db->prepare("INSERT INTO utilisateurs (nom, prenom, username, password, role, email) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            sanitize($d['nom']),
            sanitize($d['prenom']),
            sanitize($d['username']),
            $password_final, // C'est le mot de passe du directeur, mais sécurisé
            $role,
            sanitize($d['email'] ?? '')
        ]);
        jsonResponse(['success' => true, 'id' => $db->lastInsertId()]);
    } 
   elseif ($role === 'eleve') {
        try {
            $db->beginTransaction();
 
            // 1. On récupère le numéro d'inscription
            $num_inscription = sanitize($d['numero_inscription'] ?? '');
 
            // 2. IMPORTANT : On hache le numéro d'inscription pour qu'il serve de mot de passe
            // Comme ça, l'élève tape son numéro dans le champ "mot de passe" au login
            $password_eleve = password_hash($num_inscription, PASSWORD_DEFAULT);
            
            // 3. Insertion dans la table utilisateurs
            $stmtU = $db->prepare("INSERT INTO utilisateurs (nom, prenom, username, password, role) VALUES (?, ?, ?, ?, 'eleve')");
            $stmtU->execute([
                sanitize($d['nom']),
                sanitize($d['prenom']),
                sanitize($d['username']),
                $password_eleve // On enregistre le numéro haché ici
            ]);
            $userId = $db->lastInsertId();
 
            // 4. Insertion dans la table eleves
            $stmtE = $db->prepare("INSERT INTO eleves (utilisateur_id, classe_id, numero_inscription) VALUES (?, ?, ?)");
            $stmtE->execute([
                $userId,
                (int)$d['classe_id'],
                $num_inscription
            ]);
 
            $db->commit();
            jsonResponse(['success' => true, 'id' => $userId]);
        } catch (Exception $e) {
            $db->rollBack();
            jsonResponse(['error' => 'Erreur : ' . $e->getMessage()], 500);
        }
    
    }
}
// ─── PUT (Modifier un utilisateur) ───────────────────────────
if ($method === 'PUT') {
    $d = json_decode(file_get_contents('php://input'), true);
    if (!isset($d['id'])) jsonResponse(['error' => 'ID requis'], 422);
 
    $stmt = $db->prepare("UPDATE utilisateurs SET nom = ?, prenom = ?, email = ?, actif = ? WHERE id = ?");
    $stmt->execute([
        sanitize($d['nom']),
        sanitize($d['prenom']),
        sanitize($d['email'] ?? ''),
        (int)($d['actif'] ?? 1),
        (int)$d['id']
    ]);
 
    jsonResponse(['success' => true, 'message' => 'Utilisateur mis à jour']);
}
 
// ─── DELETE (Supprimer) ───────────────────────────────────────
if ($method === 'DELETE') {
    $id = (int)($_GET['id'] ?? 0);
    if (!$id) jsonResponse(['error' => 'id requis'], 422);
 
    // Vérification du rôle avant suppression
    $stmt = $db->prepare("SELECT role FROM utilisateurs WHERE id = ?");
    $stmt->execute([$id]);
    $u = $stmt->fetch();
    
    if (!$u) jsonResponse(['error' => 'Utilisateur introuvable'], 404);
    if ($u['role'] === 'directeur') jsonResponse(['error' => 'Impossible de supprimer le directeur'], 403);
 
    $db->prepare("DELETE FROM utilisateurs WHERE id = ?")->execute([$id]);
    jsonResponse(['success' => true, 'message' => 'Utilisateur supprimé']);
}