<?php
session_start();
require_once __DIR__ . '/auth.php';
require '../config/database.php';

if (empty($_SESSION['article_csrf'])) {
    $_SESSION['article_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['article_csrf'];
$error = '';
$feedback = '';

function articleSlug(string $text): string
{
    $text = strtolower(trim($text));
    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    return trim((string) $text, '-') ?: 'artikel';
}

$tableReady = false;
try {
    $tableReady = (bool) $pdo->query("SHOW TABLES LIKE 'articles'")->fetchColumn();
} catch (PDOException $exception) {
    $tableReady = false;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $posted = $_POST['csrf_token'] ?? '';
    if (!is_string($posted) || !hash_equals($csrfToken, $posted)) {
        $error = 'Sesi formulir tidak valid.';
    } elseif (!$tableReady) {
        $error = 'Tabel artikel belum tersedia. Jalankan action-02-migration.sql terlebih dahulu.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        $articleId = (int) ($_POST['article_id'] ?? 0);

        if ($action === 'delete' && $articleId > 0) {
            $pdo->prepare('DELETE FROM articles WHERE id = ?')->execute([$articleId]);
            $feedback = 'Artikel berhasil dihapus.';
        } elseif (in_array($action, ['toggle','create','update'], true)) {
            if ($action === 'toggle' && $articleId > 0) {
                $stmt = $pdo->prepare("UPDATE articles SET status = IF(status='published','draft','published'), published_at = CASE WHEN status='published' THEN NULL ELSE COALESCE(published_at, NOW()) END WHERE id = ?");
                $stmt->execute([$articleId]);
                $feedback = 'Status artikel diperbarui.';
            } else {
                $title = trim((string) ($_POST['title'] ?? ''));
                $slugInput = trim((string) ($_POST['slug'] ?? ''));
                $category = trim((string) ($_POST['category'] ?? ''));
                $excerpt = trim((string) ($_POST['excerpt'] ?? ''));
                $content = trim((string) ($_POST['content'] ?? ''));
                $status = ($_POST['status'] ?? 'draft') === 'published' ? 'published' : 'draft';
                $publishedAt = trim((string) ($_POST['published_at'] ?? ''));

                if (mb_strlen($title) < 3 || mb_strlen($excerpt) < 10 || mb_strlen($content) < 10 || $category === '') {
                    $error = 'Lengkapi judul, kategori, ringkasan, dan isi artikel.';
                } else {
                    $slug = articleSlug($slugInput !== '' ? $slugInput : $title);
                    $baseSlug = $slug;
                    for ($n = 2; ; $n++) {
                        $check = $pdo->prepare('SELECT id FROM articles WHERE slug = ? AND id != ? LIMIT 1');
                        $check->execute([$slug, $articleId]);
                        if (!$check->fetch()) break;
                        $slug = $baseSlug . '-' . $n;
                    }

                    $thumbnail = null;
                    if ($action === 'update') {
                        $old = $pdo->prepare('SELECT thumbnail FROM articles WHERE id = ?');
                        $old->execute([$articleId]);
                        $thumbnail = $old->fetchColumn() ?: null;
                    }

                    if (!empty($_FILES['thumbnail']['name'])) {
                        $file = $_FILES['thumbnail'];
                        $allowed = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
                        $finfo = new finfo(FILEINFO_MIME_TYPE);
                        $mime = $finfo->file($file['tmp_name']);
                        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                        if (!isset($allowed[$mime]) || !in_array($extension, array_values($allowed), true) || $file['size'] > 2 * 1024 * 1024) {
                            $error = 'Thumbnail harus JPG, PNG, atau WebP maksimal 2 MB.';
                        } else {
                            $directory = __DIR__ . '/../assets/uploads/articles';
                            if (!is_dir($directory)) mkdir($directory, 0775, true);
                            $name = 'article-' . bin2hex(random_bytes(12)) . '.' . $allowed[$mime];
                            if (!move_uploaded_file($file['tmp_name'], $directory . '/' . $name)) {
                                $error = 'Thumbnail gagal disimpan.';
                            } else {
                                $thumbnail = 'assets/uploads/articles/' . $name;
                            }
                        }
                    }

                    if ($error === '') {
                        $publishDate = $status === 'published'
                            ? ($publishedAt !== '' ? $publishedAt : date('Y-m-d H:i:s'))
                            : null;
                        if ($action === 'create') {
                            $stmt = $pdo->prepare("INSERT INTO articles (title,slug,category,excerpt,content,thumbnail,status,published_at) VALUES (?,?,?,?,?,?,?,?)");
                            $stmt->execute([$title,$slug,$category,$excerpt,$content,$thumbnail,$status,$publishDate]);
                            $feedback = 'Artikel berhasil ditambahkan.';
                        } else {
                            $stmt = $pdo->prepare("UPDATE articles SET title=?,slug=?,category=?,excerpt=?,content=?,thumbnail=?,status=?,published_at=? WHERE id=?");
                            $stmt->execute([$title,$slug,$category,$excerpt,$content,$thumbnail,$status,$publishDate,$articleId]);
                            $feedback = 'Artikel berhasil diperbarui.';
                        }
                    }
                }
            }
        }
    }
}

$search = trim((string) ($_GET['search'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? '');
$articles = [];
$editArticle = null;
if ($tableReady) {
    $where = [];
    $params = [];
    if ($search !== '') {
        $where[] = '(title LIKE ? OR category LIKE ?)';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }
    if (in_array($statusFilter, ['draft','published'], true)) {
        $where[] = 'status = ?';
        $params[] = $statusFilter;
    }
    $sql = 'SELECT * FROM articles';
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
    $sql .= ' ORDER BY updated_at DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $articles = $stmt->fetchAll();
    $editId = (int) ($_GET['edit'] ?? 0);
    if ($editId > 0) {
        $editStmt = $pdo->prepare('SELECT * FROM articles WHERE id = ?');
        $editStmt->execute([$editId]);
        $editArticle = $editStmt->fetch() ?: null;
    }
}
?>
<!doctype html>
<html lang="id">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Artikel - Admin WASIBU</title>
<link href="../assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet"><link href="../assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
<link rel="stylesheet" href="../assets/css/style.css"></head>
<body class="admin-app admin-shell">
<?php require __DIR__ . '/navbar.php'; ?>
<main class="container admin-main">
<div class="container-fluid px-0 py-4">
<div class="d-flex justify-content-between align-items-center mb-1"><h1 class="h3 mb-0">Artikel</h1></div>
<p class="text-secondary mb-4">Kelola artikel dan Cerita Wasibu.</p>
<?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
<?php if ($feedback): ?><div class="alert alert-success"><?= htmlspecialchars($feedback, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
<?php if (!$tableReady): ?><div class="alert alert-warning">Migration artikel belum dijalankan. Jalankan <code>action-02-migration.sql</code> secara manual.</div>
<?php else: ?>
<div class="d-flex justify-content-end mb-3"><a class="btn btn-dark" href="articles.php">+ Tambah Artikel</a></div>
<div class="card border-0 shadow-sm mb-4"><div class="card-body">
<form class="row g-2 mb-3" method="get">
<div class="col-md-5"><input class="form-control" name="search" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>" placeholder="Cari judul atau kategori"></div>
<div class="col-md-3"><select class="form-select" name="status"><option value="">Semua status</option><option value="draft" <?= $statusFilter==='draft'?'selected':'' ?>>Draft</option><option value="published" <?= $statusFilter==='published'?'selected':'' ?>>Published</option></select></div>
<div class="col-md-2"><button class="btn btn-dark">Filter</button></div>
</form>
<div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>Judul</th><th>Kategori</th><th>Status</th><th>Diperbarui</th><th>Aksi</th></tr></thead><tbody>
<?php if (!$articles): ?><tr><td colspan="5" class="text-center text-secondary py-4">Belum ada artikel.</td></tr><?php endif; ?>
<?php foreach ($articles as $article): ?>
<tr><td><?= htmlspecialchars($article['title'], ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($article['category'], ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($article['status'], ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($article['updated_at'], ENT_QUOTES, 'UTF-8') ?></td><td>
<a class="btn btn-sm btn-outline-dark" href="articles.php?edit=<?= (int) $article['id'] ?>">Edit</a>
<a class="btn btn-sm btn-outline-dark" target="_blank" href="../article.php?slug=<?= urlencode($article['slug']) ?>">Preview</a>
<form method="post" class="d-inline"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="article_id" value="<?= (int) $article['id'] ?>"><button class="btn btn-sm btn-outline-secondary"><?= $article['status']==='published'?'Sembunyikan':'Publikasikan' ?></button></form>
<form method="post" class="d-inline" onsubmit="return confirm('Hapus artikel ini?');"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="article_id" value="<?= (int) $article['id'] ?>"><button class="btn btn-sm btn-outline-danger">Hapus</button></form>
</td></tr>
<?php endforeach; ?>
</tbody></table></div>
</div></div>
<div class="card border-0 shadow-sm"><div class="card-body">
<h2 class="h5 mb-3"><?= $editArticle ? 'Edit Artikel' : 'Tambah Artikel' ?></h2>
<form method="post" enctype="multipart/form-data" class="row g-3">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
<input type="hidden" name="action" value="<?= $editArticle ? 'update' : 'create' ?>">
<input type="hidden" name="article_id" value="<?= $editArticle ? (int) $editArticle['id'] : 0 ?>">
<div class="col-md-6"><label class="form-label">Judul</label><input class="form-control" name="title" required maxlength="180" value="<?= htmlspecialchars((string) ($editArticle['title'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></div>
<div class="col-md-3"><label class="form-label">Slug (opsional)</label><input class="form-control" name="slug" maxlength="190" value="<?= htmlspecialchars((string) ($editArticle['slug'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></div>
<div class="col-md-3"><label class="form-label">Kategori</label><input class="form-control" name="category" required maxlength="100" value="<?= htmlspecialchars((string) ($editArticle['category'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></div>
<div class="col-md-8"><label class="form-label">Ringkasan</label><textarea class="form-control" name="excerpt" required maxlength="500"><?= htmlspecialchars((string) ($editArticle['excerpt'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea></div>
<div class="col-md-4"><label class="form-label">Thumbnail</label><input class="form-control" type="file" name="thumbnail" accept="image/jpeg,image/png,image/webp"></div>
<div class="col-12"><label class="form-label">Isi artikel</label><textarea class="form-control" name="content" rows="10" required><?= htmlspecialchars((string) ($editArticle['content'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea></div>
<div class="col-md-3"><label class="form-label">Status</label><select class="form-select" name="status"><option value="draft" <?= ($editArticle['status'] ?? '')==='draft'?'selected':'' ?>>Draft</option><option value="published" <?= ($editArticle['status'] ?? '')==='published'?'selected':'' ?>>Published</option></select></div>
<div class="col-md-4"><label class="form-label">Tanggal publikasi</label><input class="form-control" type="datetime-local" name="published_at" value="<?= $editArticle && $editArticle['published_at'] ? htmlspecialchars(date('Y-m-d\TH:i', strtotime($editArticle['published_at'])), ENT_QUOTES, 'UTF-8') : '' ?>"></div>
<div class="col-12"><button class="btn btn-dark">Simpan Artikel</button></div>
</form>
</div></div>
<?php endif; ?>
</div></main>
</body></html>
