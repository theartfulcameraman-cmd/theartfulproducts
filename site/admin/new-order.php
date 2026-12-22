<?php
/* Add an order by hand — expo stall, WhatsApp, phone, corporate or any custom order —
   so every order lives in one place. Items can be website products, your custom products
   (admin-only, see products.php) or a one-off item typed in on the spot. Prices are editable. */
require __DIR__ . '/_admin.php';
if (admin_ready()) { header('Location: login.php'); exit; }
require_login();

$cat = catalog();
$site = array_values(array_filter(all_products(), fn($p) => ($p['status'] ?? 'live') === 'live' && !empty($p['price'])));
$byId = []; foreach (all_products() as $p) $byId[$p['id']] = $p;
$custom = custom_products();
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
  check_csrf();
  try {
    $lines = [];
    foreach ((array)($_POST['item'] ?? []) as $row) {
      $id = (string)($row['id'] ?? '');
      if ($id === '') continue;
      $qty = max(1, min(9999, (int)($row['qty'] ?? 1)));
      $colour = clip($row['colour'] ?? '', 40); $optIdx = 0; $opt = '';
      if (str_starts_with($id, 'c:')) {                       // custom product
        $cp = custom_product((int)substr($id, 2));
        if (!$cp) throw new InvalidArgumentException('That custom product no longer exists');
        $name = $cp['name']; $personal = (bool)$cp['personal']; $default = (int)$cp['price']; $sku = custom_sku($cp);
      } elseif ($id === 'oneoff') {                            // miscellaneous: anything outside the product range, typed in for this order
        $name = clip($row['name'] ?? '', 160);
        if ($name === '') throw new InvalidArgumentException('Please say what the miscellaneous item is');
        if (trim((string)($row['price'] ?? '')) === '') throw new InvalidArgumentException('Please enter a price for “' . $name . '” (0 if it is free)');
        $personal = !empty($row['personal']); $default = 0; $sku = 'TAP-MISC';
      } elseif (isset($byId[$id])) {                           // website product
        $p = $byId[$id]; $name = $p['name']; $personal = !empty($p['personal']); 
        $vals = $p['options']['values'] ?? [];                  // shape, trail / photo…
        if ($vals) { $optIdx = max(0, min(count($vals) - 1, (int)($row['opt'] ?? 0))); $opt = $vals[$optIdx]; }
        $default = unit_price($p, $qty, $optIdx);
        $names = array_column($p['colours'] ?? [], 'name');
        if ($names && !in_array($colour, $names, true)) $colour = $names[0];
        $sku = product_sku($p, $colour);
      } else throw new InvalidArgumentException('Unknown product');
      $unit = trim((string)($row['price'] ?? '')) === '' ? $default : max(0, (int)$row['price']);
      $lines[] = ['id' => $id === 'oneoff' ? 'oneoff' : $id, 'sku' => $sku, 'name' => $name, 'qty' => $qty, 'optIdx' => $optIdx, 'opt' => $opt,
        'colour' => $colour, 'note' => mb_substr(trim((string)($row['note'] ?? '')), 0, 300), 'personal' => $personal, 'unit' => $unit, 'total' => $unit * $qty];
    }
    if (!$lines) throw new InvalidArgumentException('Please add at least one item');
    $c = [];
    foreach (['name', 'phone', 'email', 'address', 'city', 'pin'] as $k) $c[$k] = trim((string)($_POST[$k] ?? ''));
    if (!$c['name']) throw new InvalidArgumentException('Please add the customer name');
    if ($c['email'] && !filter_var($c['email'], FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Please check the email address');

    $sub = array_sum(array_column($lines, 'total'));
    $disc = max(0, min($sub, (int)($_POST['disc'] ?? 0)));
    $ship = max(0, (int)($_POST['ship'] ?? 0));
    $t = ['lines' => $lines, 'sub' => $sub, 'disc' => $disc, 'code' => $disc ? 'MANUAL' : '', 'ship' => $ship, 'wrap' => 0, 'total' => $sub - $disc + $ship];

    $pay = isset(PAYMENT[$_POST['payment_status'] ?? '']) ? $_POST['payment_status'] : 'pending';
    $method = clip($_POST['method'] ?? '', 40);
    $adv = 0;
    if ($pay === 'advance') {
      $adv = (int)($_POST['advance_paid'] ?? 0);
      if ($adv <= 0) throw new InvalidArgumentException('Please enter the advance amount received');
      if ($adv >= $t['total']) { $pay = 'paid'; $adv = 0; }   // advance covers everything = fully paid
    }
    /* order date: today (default) or a past date for an order recorded afterwards */
    $created = null;
    $day = trim((string)($_POST['order_date'] ?? ''));
    if ($day !== '' && $day !== date('Y-m-d')) {
      $d = DateTime::createFromFormat('!Y-m-d', $day);
      if (!$d || $d->format('Y-m-d') !== $day) throw new InvalidArgumentException('Please check the order date');
      if ($day > date('Y-m-d')) throw new InvalidArgumentException('The order date can\'t be in the future');
      if ($day < '2020-01-01') throw new InvalidArgumentException('Please check the order date (before 2020)');
      $created = $day . ' 12:00:00';
    }
    $o = order_create($t, $c, (string)($_POST['note'] ?? ''), 'manual', null, $pay, $method, !empty($_POST['marketing']), $created);
    $oid = (int)$o['id'];
    if ($created) add_event($oid, 'created', 'Past order: order date ' . date('d M Y', strtotime($created)) . ', recorded ' . date('d M Y, g:ia'));
    if ($adv) { order_update($oid, ['advance_paid' => $adv]); add_event($oid, 'paid', 'Advance ' . inr($adv) . ' received' . ($method ? " · $method" : '') . ' · ' . inr($t['total'] - $adv) . ' due'); }
    $stage = isset(STAGES[$_POST['stage'] ?? '']) ? $_POST['stage'] : 'new';
    if ($stage === 'new' && in_array($pay, ['paid', 'advance', 'cod'], true) && array_filter($lines, fn($l) => $l['personal'])) $stage = 'awaiting_route';
    if ($stage !== 'new') order_update($oid, ['stage' => $stage]);
    if (!empty($_FILES['photos'])) {
      try { [, $perr] = save_order_photos($oid, $_FILES['photos']); } catch (RuntimeException $e) { $perr = [$e->getMessage()]; }
      if ($perr) add_event($oid, 'photo', 'Some photos were not saved: ' . implode('; ', $perr));
    }
    if (!empty($_POST['source_label'])) add_event($oid, 'created', 'Order from: ' . clip($_POST['source_label'], 80));
    if ($pay === 'paid') add_event($oid, 'paid', 'Marked paid by hand' . ($method ? " · $method" : ''));
    if (!empty($_POST['send_email']) && $c['email']) {
      email_order_confirmation(order_get($oid));
      db()->prepare('UPDATE orders SET confirm_emails_sent = 1 WHERE id = ?')->execute([$oid]);
      add_event($oid, 'email', 'Confirmation sent to ' . $c['email']);
    }
    flash('Order ' . $o['order_no'] . ' added.');
    header('Location: order.php?id=' . $oid); exit;
  } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
}

/* one product <select>, reused for every row */
$options = '<option value="">— choose —</option><optgroup label="Website products">';
foreach ($site as $p) $options .= '<option value="' . e($p['id']) . '" data-price="' . (int)$p['price'] . '" data-colours="' . e(json_encode(array_column($p['colours'] ?? [], 'name'))) . '"'
  . (empty($p['options']) ? '' : ' data-opts="' . e(json_encode($p['options'])) . '"') . '>' . e(product_sku($p) . ' · ' . $p['name']) . '</option>';
$options .= '</optgroup>';
if ($custom) {
  $options .= '<optgroup label="Custom products (not on website)">';
  foreach ($custom as $cp) $options .= '<option value="c:' . (int)$cp['id'] . '" data-price="' . (int)$cp['price'] . '">' . e(custom_sku($cp) . ' · ' . $cp['name']) . '</option>';
  $options .= '</optgroup>';
}
$options .= '<optgroup label="Anything else"><option value="oneoff" data-price="">TAP-MISC · Miscellaneous (anything else)</option></optgroup>';

$hasColours = (bool)array_filter($site, fn($p) => !empty($p['colours']));   // the Colour column shows only if some product has colours
page_start('New order', 'new-order.php');
?>
<?php if (!$hasColours): ?><style>.itemrow2 .colour { display: none; } @media (min-width: 761px) { .items-head, .itemrow2 { grid-template-columns: 2.2fr 70px 110px 2.4fr; } }</style><?php endif; ?>
<h1>Add an order by hand</h1>
<p class="muted">For expo-stall, WhatsApp, phone, corporate or any custom order. Items can be website products, your
  <a href="products.php">custom products</a> (never shown on the website), or <b>Miscellaneous</b> for anything outside your products
  (pick it at the bottom of the product list and type what it is). Prices can be changed per order.</p>
<?php if ($error): ?><p class="warn"><?= e($error) ?></p><?php endif; ?>
<form method="post" class="card form" id="nf" enctype="multipart/form-data">
  <?= csrf_field() ?>
  <h2 class="full">Items</h2>
  <div class="full items-head"><span>Product</span><span>Qty</span><span>Price each (₹)</span><?php if ($hasColours): ?><span>Colour</span><?php endif; ?><span>Event / name / details</span></div>
  <div class="full" id="rows">
    <?php for ($i = 0; $i < 3; $i++): ?>
      <div class="itemrow2" data-i="<?= $i ?>">
        <div class="pick"><select name="item[<?= $i ?>][id]" class="prod"><?= $options ?></select>
          <select name="item[<?= $i ?>][opt]" class="opt" aria-label="Option" hidden></select>
          <input name="item[<?= $i ?>][name]" class="oneoff" placeholder="What is it? e.g. Printed nameplate, gift hamper" hidden>
          <label class="chk oneoff" hidden><input type="checkbox" name="item[<?= $i ?>][personal]" value="1"> needs route file</label></div>
        <input name="item[<?= $i ?>][qty]" type="number" min="1" value="1" aria-label="Quantity">
        <input name="item[<?= $i ?>][price]" type="number" min="0" class="price" placeholder="price" aria-label="Price each">
        <select name="item[<?= $i ?>][colour]" class="colour" aria-label="Colour"><option value="">—</option></select>
        <input name="item[<?= $i ?>][note]" placeholder="Event, name, time, size…" aria-label="Details">
      </div>
    <?php endfor; ?>
  </div>
  <div class="full actions"><button type="button" class="btn ghost sm" id="addrow">+ Add another item</button><span class="muted" id="subtotal"></span></div>

  <h2 class="full">Customer</h2>
  <label>Name<input name="name" required></label>
  <label>Phone<input name="phone" inputmode="tel"></label>
  <label>Email <small class="muted">(for the confirmation)</small><input name="email" type="email"></label>
  <label>Order came from<input name="source_label" placeholder="Pune Marathon expo, Instagram DM, referral…" list="srcs"></label>
  <datalist id="srcs"><option value="Expo stall"><option value="WhatsApp"><option value="Instagram"><option value="Phone call"><option value="Corporate"><option value="Referral"></datalist>
  <label class="full">Address<textarea name="address" rows="2" placeholder="Leave empty if collected in person"></textarea></label>
  <label>City<input name="city"></label>
  <label>PIN<input name="pin" inputmode="numeric"></label>

  <h2 class="full">Payment &amp; status</h2>
  <label>Order date <small class="muted">(change it to record a past order)</small>
    <input name="order_date" type="date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" min="2020-01-01" required>
    <small class="muted" data-past hidden>Past order: it's saved with this date and counts in that day's sales.</small></label>
  <label>Payment<select name="payment_status"><option value="paid">Paid in full</option><option value="advance">Advance paid</option><option value="pending">Not paid yet</option><option value="cod">Cash on delivery</option></select></label>
  <label data-advance hidden>Advance received (₹, any amount)<input name="advance_paid" type="number" min="1" placeholder="e.g. 1000"><small class="muted" data-due></small></label>
  <label>Method<select name="method"><option>UPI</option><option>Cash</option><option>Card</option><option>Bank transfer</option><option>Payment link</option><option>Invoice</option></select></label>
  <label>Shipping charge (₹)<input name="ship" type="number" min="0" value="0"></label>
  <label>Discount (₹)<input name="disc" type="number" min="0" value="0"></label>
  <label>Starting stage<select name="stage"><?php foreach (STAGES as $k => $label): ?><option value="<?= $k ?>"><?= $label ?></option><?php endforeach; ?></select></label>
  <label class="full">Note<textarea name="note" rows="2"></textarea></label>
  <label class="full">Photos <small class="muted">(optional: the piece, a reference, a payment screenshot…)</small><input type="file" name="photos[]" accept="image/*" multiple data-photos></label>
  <div class="ppreview full" data-photo-preview></div>
  <label class="full chk"><input type="checkbox" name="send_email" value="1"> Email the customer an order confirmation</label>
  <label class="full chk"><input type="checkbox" name="marketing" value="1"> Customer agreed to receive new products &amp; offers (WhatsApp / email)</label>
  <button class="btn primary">Add order</button>
</form>
<script src="photos.js?v=1"></script>
<script>
/* past order: once a date before today is picked, suggest Delivered and don't email the customer (both can be changed back) */
(() => {
  const f = document.getElementById('nf'), d = f.order_date, hint = f.querySelector('[data-past]'), today = d.max;
  let was = false;
  d.addEventListener('change', () => {
    const past = !!d.value && d.value < today;
    hint.hidden = !past;
    if (past && !was) { if (f.stage.value === 'new') f.stage.value = 'delivered'; f.send_email.checked = false; }
    if (!past && was && f.stage.value === 'delivered') f.stage.value = 'new';
    was = past;
  });
})();
/* show the advance-amount box only when "Advance paid" is picked */
document.querySelectorAll('select[name="payment_status"]').forEach(sel => {
  const box = sel.form.querySelector('[data-advance]'); if (!box) return;
  const inp = box.querySelector('input'), due = box.querySelector('[data-due]'), f = sel.form;
  const rs = n => '₹' + Math.round(n).toLocaleString('en-IN');
  const orderTotal = () => {   // order page knows its total; the new-order form adds it up from the rows
    if (box.dataset.total) return +box.dataset.total;
    let s = 0;
    f.querySelectorAll('.itemrow2').forEach(r => { if (r.querySelector('.prod').value) s += (+r.querySelector('.price').value || 0) * (+r.querySelector('[name$="[qty]"]').value || 0); });
    return Math.max(0, s - (+f.disc.value || 0) + (+f.ship.value || 0));
  };
  const sync = () => {
    box.hidden = sel.value !== 'advance'; inp.required = !box.hidden;
    const t = orderTotal(), a = +inp.value || 0;
    due.textContent = !t ? 'Add items to see the balance' : !a ? 'Order total ' + rs(t) + ': type any amount received'
      : a >= t ? 'Covers the full ' + rs(t) + ': will be saved as Paid' : 'Balance due: ' + rs(t - a) + ' of ' + rs(t);
  };
  sel.addEventListener('change', sync); f.addEventListener('input', sync); f.addEventListener('change', sync); sync();
});
(() => {
  const rows = document.getElementById('rows'), inr = n => '₹' + Math.round(n).toLocaleString('en-IN');
  const wire = row => {
    const sel = row.querySelector('.prod'), price = row.querySelector('.price'), colour = row.querySelector('.colour');
    sel.addEventListener('change', () => {
      const o = sel.selectedOptions[0], one = sel.value === 'oneoff';
      row.querySelectorAll('.oneoff').forEach(el => el.hidden = !one);
      price.value = o && o.dataset.price ? o.dataset.price : '';
      const cols = o && o.dataset.colours ? JSON.parse(o.dataset.colours) : [];
      colour.innerHTML = cols.length ? cols.map(c => '<option>' + c.replace(/</g, '&lt;') + '</option>').join('') : '<option value="">—</option>';
      const op = o && o.dataset.opts ? JSON.parse(o.dataset.opts) : null, os = row.querySelector('.opt');   // shape, trail / photo…
      os.hidden = !op;
      os.innerHTML = op ? op.values.map((v, i) => '<option value="' + i + '">' + (op.label + ': ' + v).replace(/</g, '&lt;') + '</option>').join('') : '';
      total();
    });
    row.querySelector('.opt').addEventListener('change', e => {
      const o = sel.selectedOptions[0], op = JSON.parse(o.dataset.opts);
      if (op.extra) { price.value = +o.dataset.price + (op.extra[+e.target.value] || 0); total(); }
    });
  };
  const total = () => {
    let s = 0;
    rows.querySelectorAll('.itemrow2').forEach(r => { if (r.querySelector('.prod').value) s += (+r.querySelector('.price').value || 0) * (+r.querySelector('[name$="[qty]"]').value || 0); });
    document.getElementById('subtotal').textContent = s ? 'Items total: ' + inr(s) : '';
  };
  rows.querySelectorAll('.itemrow2').forEach(wire);
  rows.addEventListener('input', total);
  document.getElementById('addrow').addEventListener('click', () => {
    const last = rows.lastElementChild, i = +last.dataset.i + 1, row = last.cloneNode(true);
    row.dataset.i = i;
    row.querySelectorAll('[name]').forEach(el => { el.name = el.name.replace(/item\[\d+\]/, 'item[' + i + ']'); if (el.type === 'checkbox') el.checked = false; else if (el.tagName !== 'SELECT') el.value = el.name.endsWith('[qty]') ? 1 : ''; });
    row.querySelector('.prod').value = ''; row.querySelector('.colour').innerHTML = '<option value="">—</option>';
    row.querySelectorAll('.oneoff').forEach(el => el.hidden = true);
    row.querySelector('.opt').hidden = true; row.querySelector('.opt').innerHTML = '';
    rows.appendChild(row); wire(row);
  });
})();
</script>
<?php page_end();
