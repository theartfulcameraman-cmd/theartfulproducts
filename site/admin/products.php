<?php
/* Products
   - All products (default): every product in one list. Website products from data.js (built in),
     website products added here, and custom products (admin only, never on the website).
   - Add / edit (?add=1, ?edit=ID): choose Website (sold on the shop, with photos) or Custom
     (only offered in + New order, for orders from outside the website). */
require __DIR__ . '/_admin.php';
if (admin_ready()) { header('Location: login.php'); exit; }
require_login();

const MAX_PRODUCT_PHOTOS = 8;
$cats = (array)(catalog()['cats'] ?? []);
$catName = []; foreach ($cats as $c) $catName[$c['id']] = $c['name'];
$sports = (array)(catalog()['sports'] ?? []);

function slugify(string $s): string { return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($s)), '-') ?: 'product'; }
function product_images(array $cp): array { return json_decode((string)($cp['images'] ?? ''), true) ?: []; }
/* every SKU in use, except the product being edited */
function skus_taken(int $exceptId): array {
  $taken = array_map('product_sku', catalog()['products']);
  foreach (custom_products(false, null) as $o) if ((int)$o['id'] !== $exceptId) $taken[] = custom_sku($o);
  return $taken;
}

$edit = isset($_GET['edit']) ? custom_product((int)$_GET['edit']) : null;
$adding = !$edit && isset($_GET['add']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
  check_csrf();
  $action = $_POST['action'] ?? 'save';
  $pid = (int)($_POST['id'] ?? 0);

  if (in_array($action, ['archive', 'restore', 'delete'], true)) {
    $cp = custom_product($pid);
    $where = $cp && product_kind($cp) === 'website' ? 'the website' : '+ New order';
    if ($cp && $action !== 'delete') {
      db()->prepare('UPDATE custom_products SET active = ? WHERE id = ?')->execute([$action === 'restore' ? 1 : 0, $pid]);
      flash('“' . $cp['name'] . '” ' . ($action === 'restore' ? "restored; it is on $where again." : "archived; it is no longer on $where."));
    } elseif ($cp) {
      // permanent; only for archived products. Past orders keep the product's name and price.
      if ((int)$cp['active']) flash('Archive the product first; only archived products can be deleted.');
      else {
        foreach (product_images($cp) as $f) @unlink(product_img_dir() . '/' . basename($f));
        db()->prepare('DELETE FROM custom_products WHERE id = ?')->execute([$pid]);
        flash('“' . $cp['name'] . '” deleted permanently. Past orders still show it.');
      }
    }
    header('Location: products.php'); exit;
  }

  if ($action === 'remove_image') {
    $cp = custom_product($pid);
    if ($cp) {
      $f = basename((string)($_POST['file'] ?? ''));
      $imgs = array_values(array_filter(product_images($cp), fn($x) => $x !== $f));
      if (count($imgs) !== count(product_images($cp))) {
        @unlink(product_img_dir() . '/' . $f);
        db()->prepare('UPDATE custom_products SET images = ? WHERE id = ?')->execute([json_encode($imgs), $pid]);
        flash('Photo removed.');
      }
    }
    header('Location: products.php?edit=' . $pid . '#photos'); exit;
  }

  /* ---- save (add or edit) ---- */
  $old = $pid ? custom_product($pid) : null;
  $kind = ($_POST['kind'] ?? 'custom') === 'website' ? 'website' : 'custom';
  $f = [
    'name' => clip($_POST['name'] ?? '', 160),
    'price' => max(0, (int)($_POST['price'] ?? 0)),
    'category' => clip($kind === 'website' ? ($_POST['web_category'] ?? '') : ($_POST['category'] ?? ''), 80),
    'description' => mb_substr(trim((string)($_POST['description'] ?? '')), 0, 4000),
    'short' => clip($_POST['short'] ?? '', 300),
    'specs' => mb_substr(trim((string)($_POST['specs'] ?? '')), 0, 2000),
    'sports' => implode(',', array_values(array_intersect((array)($_POST['sports'] ?? []), array_column($sports, 'id')))),
    'personal' => empty($_POST['personal']) ? 0 : 1,
    'active' => $old ? (empty($_POST['active']) ? 0 : 1) : 1,
    'sku' => strtoupper(preg_replace('/[^A-Z0-9-]/i', '', (string)($_POST['sku'] ?? ''))),
  ];
  $back = 'products.php?' . ($pid ? 'edit=' . $pid : 'add=1&kind=' . $kind);
  $problem = '';
  if ($f['name'] === '') $problem = 'Please give the product a name.';
  elseif ($kind === 'website' && !isset($catName[$f['category']])) $problem = 'Please pick the website category for this product.';
  elseif ($kind === 'website' && $f['price'] <= 0) $problem = 'A website product needs a price (customers pay this online).';
  elseif ($f['sku'] !== '' && in_array($f['sku'], skus_taken($pid), true)) $problem = 'SKU ' . $f['sku'] . ' is already used. Pick another or leave it empty for an automatic one.';
  if ($problem) { flash($problem); header('Location: ' . $back); exit; }

  if ($old) {
    db()->prepare('UPDATE custom_products SET kind=?, name=?, price=?, category=?, description=?, short=?, specs=?, sports=?, personal=?, active=? WHERE id=?')
      ->execute([$kind, $f['name'], $f['price'], $f['category'], $f['description'], $f['short'], $f['specs'], $f['sports'], $f['personal'], $f['active'], $pid]);
  } else {
    db()->prepare('INSERT INTO custom_products (created_at, kind, name, price, category, description, short, specs, sports, personal, active, images) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
      ->execute([now(), $kind, $f['name'], $f['price'], $f['category'], $f['description'], $f['short'], $f['specs'], $f['sports'], $f['personal'], 1, '[]']);
    $pid = (int)db()->lastInsertId();
  }
  $cp = custom_product($pid);

  /* website products get a permanent web address (product.html?id=<slug>) the first time */
  if ($kind === 'website' && empty($cp['slug'])) {
    $used = array_column(catalog()['products'], 'id');
    foreach (custom_products(false, null) as $o) if ((int)$o['id'] !== $pid && !empty($o['slug'])) $used[] = $o['slug'];
    $base = slugify($f['name']); $slug = $base; $n = 2;
    while (in_array($slug, $used, true)) $slug = $base . '-' . $n++;
    db()->prepare('UPDATE custom_products SET slug = ? WHERE id = ?')->execute([$slug, $pid]);
    $cp = custom_product($pid);
  }
  /* SKU: the one typed, else fixed automatically now so later edits don't change it */
  if ($f['sku'] !== '') $sku = $f['sku'];
  elseif (empty($cp['sku'])) {
    $auto = custom_sku(['sku' => ''] + $cp); $taken = skus_taken($pid); $sku = $auto; $n = 2;
    while (in_array($sku, $taken, true)) $sku = $auto . $n++;
  } else $sku = $cp['sku'];
  db()->prepare('UPDATE custom_products SET sku = ? WHERE id = ?')->execute([$sku, $pid]);

  /* photos (website products) */
  $msg = '';
  if ($kind === 'website' && !empty($_FILES['photos'])) {
    try {
      [$ok, $errs] = store_images($_FILES['photos'], product_img_dir(), 'p' . $pid);
      $imgs = array_merge(product_images($cp), array_column($ok, 0));
      foreach (array_slice($imgs, MAX_PRODUCT_PHOTOS) as $extra) @unlink(product_img_dir() . '/' . $extra);
      $imgs = array_slice($imgs, 0, MAX_PRODUCT_PHOTOS);
      db()->prepare('UPDATE custom_products SET images = ? WHERE id = ?')->execute([json_encode($imgs), $pid]);
      if ($errs) $msg = ' ' . implode('. ', $errs) . '.';
    } catch (RuntimeException $e) { $msg = ' ' . $e->getMessage() . '.'; }
  }
  flash(($old ? 'Saved “' : 'Added “') . $f['name'] . '”. ' . ($kind === 'website'
    ? ($f['active'] ? 'It is live on the website and in + New order.' : 'It is archived, so it is hidden from the website.')
    : 'It is offered in + New order only (never on the website).') . $msg);
  header('Location: ' . (!$old && $kind === 'website' ? 'products.php?edit=' . $pid . '&added=1' : 'products.php')); exit;
}

/* ---------------------------------------------------------------- list data */
$sold = [];
foreach (db()->query("SELECT items FROM orders WHERE payment_status IN ('paid','advance','cod') AND stage <> 'cancelled' AND COALESCE(archived,0) = 0")->fetchAll() as $o)
  foreach (json_decode($o['items'] ?: '[]', true) ?: [] as $l) $sold[(string)($l['id'] ?? '')] = ($sold[(string)($l['id'] ?? '')] ?? 0) + (int)($l['qty'] ?? 0);

$rows = [];
foreach (catalog()['products'] as $p) $rows[] = ['type' => 'built', 'sku' => product_sku($p), 'name' => $p['name'], 'cat' => $catName[$p['cat']] ?? $p['cat'],
  'price' => (int)($p['price'] ?? 0), 'sold' => $sold[$p['id']] ?? 0, 'img' => $p['images'][0] ?? '', 'active' => ($p['status'] ?? 'live') === 'live', 'url' => '../product-' . $p['id'] . '.html', 'p' => $p];
foreach (custom_products(false, null) as $cp) {
  $web = product_kind($cp) === 'website'; $im = product_images($cp);
  $rows[] = ['type' => $web ? 'website' : 'custom', 'sku' => custom_sku($cp), 'name' => $cp['name'], 'cat' => $web ? ($catName[$cp['category']] ?? $cp['category']) : $cp['category'],
    'price' => (int)$cp['price'], 'sold' => $sold[$web ? $cp['slug'] : 'c:' . $cp['id']] ?? 0, 'img' => $im ? '../api/img.php?f=' . rawurlencode($im[0]) : '',
    'active' => (bool)$cp['active'], 'url' => $web ? '../product.html?id=' . rawurlencode($cp['slug']) : '', 'cp' => $cp];
}
$filters = ['all' => 'All', 'website' => 'On the website', 'custom' => 'Custom (admin only)', 'archived' => 'Archived'];
$fv = isset($filters[$_GET['show'] ?? '']) ? $_GET['show'] : 'all';
$in = fn(array $r, string $f) => $f === 'all' ? true : ($f === 'archived' ? !$r['active'] : ($f === 'website' ? $r['active'] && $r['type'] !== 'custom' : $r['active'] && $r['type'] === 'custom'));
$count = []; foreach ($filters as $k => $_) $count[$k] = count(array_filter($rows, fn($r) => $in($r, $k)));

/* ---------------------------------------------------------------- page */
if ($edit || $adding):
  $kind = $edit ? product_kind($edit) : (($_GET['kind'] ?? '') === 'custom' ? 'custom' : 'website');
  $imgs = $edit ? product_images($edit) : [];
  $mySports = $edit ? array_filter(explode(',', (string)($edit['sports'] ?? ''))) : array_column($sports, 'id');
  page_start($edit ? 'Edit product' : 'Add product', 'products.php?add=1');
?>
<p class="back"><a href="products.php">← All products</a></p>
<h1><?= $edit ? 'Edit ' . e($edit['name']) : 'Add a product' ?></h1>
<?php if (!empty($_GET['added']) && $edit && $kind === 'website'): ?>
  <p class="flash">It's on the website: <a href="../product.html?id=<?= e(rawurlencode($edit['slug'])) ?>" target="_blank" rel="noopener">see the product page ↗</a></p>
<?php endif; ?>
<form method="post" class="card form" enctype="multipart/form-data" id="pf">
  <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
  <div class="full kindpick">
    <label class="kopt"><input type="radio" name="kind" value="website" <?= $kind === 'website' ? 'checked' : '' ?>>
      <span><b>Website product</b><small>Sold on theartfulproducts.com: customers can see it, add it to the cart and pay online. Also offered in + New order.</small></span></label>
    <label class="kopt"><input type="radio" name="kind" value="custom" <?= $kind === 'custom' ? 'checked' : '' ?>>
      <span><b>Custom product</b><small>Only for orders you get outside the website (expo, WhatsApp, corporate). Offered in + New order, never shown on the website.</small></span></label>
  </div>

  <label class="full">Name<input name="name" required value="<?= e($edit['name'] ?? '') ?>" placeholder="e.g. 3D Trail Coaster"></label>
  <label>Price (₹)<input name="price" type="number" min="0" value="<?= (int)($edit['price'] ?? 0) ?: '' ?>" placeholder="e.g. 499"></label>
  <label>SKU <small class="muted">(leave empty = automatic)</small><input name="sku" value="<?= e($edit ? custom_sku($edit) : '') ?>" placeholder="automatic" style="text-transform:uppercase"></label>

  <label class="web-only">Website category<select name="web_category"><option value="">— choose —</option>
    <?php foreach ($cats as $c): ?><option value="<?= e($c['id']) ?>" <?= ($edit['category'] ?? '') === $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></label>
  <label class="custom-only">Category <small class="muted">(optional)</small><input name="category" value="<?= e($kind === 'custom' ? ($edit['category'] ?? '') : '') ?>" placeholder="Awards, Gifts…" list="cats"></label>
  <datalist id="cats"><?php foreach (array_unique(array_filter(array_column(custom_products(false, 'custom'), 'category'))) as $c): ?><option value="<?= e($c) ?>"><?php endforeach; ?></datalist>

  <label class="full web-only">Short line <small class="muted">(shown under the name, e.g. "Your route on a cork coaster")</small><input name="short" maxlength="300" value="<?= e($edit['short'] ?? '') ?>"></label>
  <label class="full">Description <small class="muted web-only">(on the product page)</small><small class="muted custom-only">(only you see this)</small><textarea name="description" rows="4"><?= e($edit['description'] ?? '') ?></textarea></label>
  <label class="full web-only">Details <small class="muted">(one per line, e.g. "Approx. 90 mm round")</small><textarea name="specs" rows="3"><?= e($edit['specs'] ?? '') ?></textarea></label>
  <div class="full web-only"><span class="label">Sports <small class="muted">(for the shop filters; leave all unticked if it isn't sport-specific)</small></span>
    <div class="actions"><?php foreach ($sports as $s): ?><label class="chk"><input type="checkbox" name="sports[]" value="<?= e($s['id']) ?>" <?= in_array($s['id'], $mySports, true) ? 'checked' : '' ?>> <?= e($s['name']) ?></label><?php endforeach; ?></div></div>

  <div class="full web-only" id="photos"><span class="label">Photos <small class="muted">(the first one is the main photo; up to <?= MAX_PRODUCT_PHOTOS ?>. Without photos the site shows a drawing.)</small></span>
    <?php if ($imgs): ?><div class="pgrid"><?php foreach ($imgs as $im): ?>
      <figure><img src="../api/img.php?f=<?= e(rawurlencode($im)) ?>" alt=""><figcaption><button class="link" form="rm-<?= e(md5($im)) ?>">Remove</button></figcaption></figure>
    <?php endforeach; ?></div><?php endif; ?>
    <input type="file" name="photos[]" accept="image/*" multiple data-photos>
    <div class="ppreview" data-photo-preview></div></div>

  <label class="full chk"><input type="checkbox" name="personal" value="1" <?= !empty($edit['personal']) ? 'checked' : '' ?>> Needs a route file / personal details <small class="muted">(website: shows the "your event &amp; details" box; orders start as "Awaiting route file")</small></label>
  <?php if ($edit): ?><label class="full chk"><input type="checkbox" name="active" value="1" <?= !empty($edit['active']) ? 'checked' : '' ?>> Active <small class="muted">(untick to archive: hidden from the website and + New order; past orders keep it)</small></label><?php endif; ?>
  <div class="actions full"><button class="btn primary"><?= $edit ? 'Save product' : 'Add product' ?></button><a class="btn ghost" href="products.php">Cancel</a>
    <?php if ($edit && $kind === 'website' && $edit['slug']): ?><a class="btn ghost" href="../product.html?id=<?= e(rawurlencode($edit['slug'])) ?>" target="_blank" rel="noopener">View on website ↗</a><?php endif; ?></div>
</form>
<?php foreach ($imgs as $im): ?>
  <form method="post" id="rm-<?= e(md5($im)) ?>" onsubmit="return confirm('Remove this photo?')"><?= csrf_field() ?><input type="hidden" name="action" value="remove_image"><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><input type="hidden" name="file" value="<?= e($im) ?>"></form>
<?php endforeach; ?>
<script src="photos.js?v=1"></script>
<script>
/* show the fields for the chosen kind */
(() => {
  const f = document.getElementById('pf');
  const sync = () => {
    const web = f.kind.value === 'website';
    f.querySelectorAll('.web-only').forEach(el => el.hidden = !web);
    f.querySelectorAll('.custom-only').forEach(el => el.hidden = web);
    f.web_category.required = web; f.price.required = web;
  };
  f.querySelectorAll('input[name=kind]').forEach(r => r.addEventListener('change', sync)); sync();
})();
</script>
<?php page_end(); exit; endif; ?>

<?php page_start('All products', 'products.php'); ?>
<div class="ohead"><div><h1>All products</h1>
  <p class="muted">Everything you sell: website products and custom products (admin only, for orders from outside the website).</p></div>
  <div class="actions"><a class="btn primary" href="products.php?add=1">+ Add product</a></div></div>

<form hidden><?= csrf_field() ?></form>
<div class="bar"><div class="tabs">
  <?php foreach ($filters as $k => $label): ?><a href="?show=<?= $k ?>" class="<?= $k === $fv ? 'on' : '' ?>"><?= e($label) ?> <em><?= $count[$k] ?></em></a><?php endforeach; ?>
</div></div>

<?php $list = array_values(array_filter($rows, fn($r) => $in($r, $fv))); ?>
<?php if (!$list): ?><div class="empty">Nothing here. <a href="products.php?add=1">Add a product</a>.</div><?php else: ?>
<div class="table">
  <div class="tr th prow"><span></span><span>Product</span><span>Type</span><span>Price</span><span>Sold</span><span></span></div>
  <?php foreach ($list as $r): $cp = $r['cp'] ?? null; ?>
  <div class="tr prow">
    <span class="pthumb"><?= $r['img'] ? '<img src="' . e(str_starts_with($r['img'], '../') ? $r['img'] : '../' . $r['img']) . '" alt="" loading="lazy">' : '' ?></span>
    <span><span class="sku"><?= e($r['sku']) ?></span><br><b><?= e($r['name']) ?></b><small><?= e($r['cat']) ?><?= $cp && $cp['personal'] ? ' · personalised' : (!$cp && !empty($r['p']['personal']) ? ' · personalised' : '') ?></small></span>
    <span><?php if ($r['type'] === 'custom'): ?><span class="tag">Custom · admin only</span>
      <?php else: ?><span class="tag tag-web">Website</span><?= $r['type'] === 'built' ? '<small>built in</small>' : '<small>added here</small>' ?><?php endif; ?>
      <?= $r['active'] ? '' : '<span class="tag">Archived</span>' ?></span>
    <span class="num"><?= inr($r['price']) ?></span>
    <span class="num"><?= (int)$r['sold'] ?></span>
    <span class="actions">
      <?php if ($r['url'] && $r['active']): ?><a class="btn ghost sm" href="<?= e($r['url']) ?>" target="_blank" rel="noopener">View ↗</a><?php endif; ?>
      <?php if ($cp): $hid = csrf_field() . '<input type="hidden" name="id" value="' . (int)$cp['id'] . '">'; ?>
        <a href="?edit=<?= (int)$cp['id'] ?>" class="btn ghost sm">Edit</a>
        <?php if ($cp['active']): ?>
          <form method="post"><?= $hid ?><input type="hidden" name="action" value="archive"><button class="btn sm arch">Archive</button></form>
        <?php else: ?>
          <form method="post"><?= $hid ?><input type="hidden" name="action" value="restore"><button class="btn ghost sm">Restore</button></form>
          <form method="post" onsubmit="return confirm('Delete “<?= e(addslashes($cp['name'])) ?>” permanently? Past orders keep its name and price.')"><?= $hid ?><input type="hidden" name="action" value="delete"><button class="btn danger sm">Delete</button></form>
        <?php endif; ?>
      <?php else: ?><small class="muted" title="These four are part of the website's code (data.js). Ask Claude to change them.">built in</small><?php endif; ?>
    </span>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<section class="card" style="margin-top:20px">
  <h2>SKU guide</h2>
  <p class="muted">Every item in an order gets a SKU. Read it left to right: <b>TAP</b> (The Artful Products) · <b>category</b> · <b>product</b>.
    For example <span class="sku">TAP-FRM-TER</span> = Frame · Terrain Award Frame. Orders from before 22 Dec 2026 can also end in a colour code, e.g. <span class="sku">-OAK</span>.</p>
  <div class="skugrid">
    <div><h3>Website products</h3>
      <?php foreach (all_products() as $p): ?>
        <p><span class="sku"><?= e(product_sku($p)) ?></span> <?= e($p['name']) ?><?php if (!empty($p['colours'])): ?><br><small class="muted">colours: <?= e(implode(', ', array_map(fn($c) => product_sku($p, $c['name']), $p['colours']))) ?></small><?php endif; ?></p>
      <?php endforeach; ?></div>
    <div><h3>Codes</h3>
      <?php $cols = []; foreach (all_products() as $p) foreach ($p['colours'] ?? [] as $c) if (!empty($c['code'])) $cols[$c['code']] = $c['name']; ksort($cols); ?>
      <p><b>Category</b><br><?php foreach ($cats as $c): ?><span class="sku"><?= e($c['code'] ?? '') ?></span> <?= e($c['name']) ?><br><?php endforeach; ?>
        <span class="sku">CUS</span> Custom product (admin only)<br><span class="sku">MISC</span> Miscellaneous: anything outside your products, typed into an order (older orders show ONEOFF)</p>
      <?php if ($cols): ?><p><b>Colour</b><br><?php foreach ($cols as $k => $v): ?><span class="sku"><?= e($k) ?></span> <?= e($v) ?><br><?php endforeach; ?></p><?php endif; ?>
      <p class="muted">Custom products: <span class="sku">TAP-CUS-AWA-003</span> = custom · first 3 letters of its category (Awards) · product number 3.
        Website products added here: <span class="sku">TAP-MAG-COA</span> = category · first 3 letters of the name.</p></div>
  </div>
</section>
<?php page_end();
