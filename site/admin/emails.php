<?php
/* Preview the emails customers (and you) receive, exactly as they are built for sending.
   With ?order=ID it uses that order; otherwise a sample order. Nothing is sent from this page. */
require __DIR__ . '/_admin.php';
if (admin_ready()) { header('Location: login.php'); exit; }
require_login();

const EMAIL_TYPES = [
  'confirmation' => ['Order confirmation', 'to the customer when an order is paid (or added with "Email the customer")'],
  'shipped'      => ['Shipped', 'to the customer when you mark an order Shipped'],
  'login'        => ['Login code', 'to a customer who signs in to My account'],
  'owner'        => ['New order alert', 'to you, for every paid website order'],
];
$type = isset(EMAIL_TYPES[$_GET['type'] ?? '']) ? $_GET['type'] : 'confirmation';
$o = !empty($_GET['order']) ? order_get((int)$_GET['order']) : null;
$sample = !$o;
if ($sample) {
  /* a made-up order using the first products in the catalogue, so every part of the email shows */
  $lines = []; $sub = 0;
  foreach (array_slice(array_values(array_filter(catalog()['products'], fn($p) => !empty($p['price']))), 0, 2) as $i => $p) {
    $colour = $p['colours'][0]['name'] ?? '';
    $lines[] = ['id' => $p['id'], 'sku' => product_sku($p, $colour), 'name' => $p['name'], 'qty' => $i + 1, 'colour' => $colour, 'opt' => $p['options']['values'][0] ?? '',
                'note' => !empty($p['personal']) ? 'Pune Half Marathon 2026 · 21.1 km · 1:52:30' : '', 'personal' => !empty($p['personal']),
                'unit' => (int)$p['price'], 'total' => (int)$p['price'] * ($i + 1)];
    $sub += (int)$p['price'] * ($i + 1);
  }
  $ship = $sub >= (int)(catalog()['site']['freeShippingAbove'] ?? 0) ? 0 : (int)(catalog()['site']['shippingFlat'] ?? 0);
  $o = ['id' => 0, 'order_no' => 'TAP1234', 'name' => 'Aarav Sharma', 'email' => 'customer@example.com', 'phone' => '+91 98765 43210',
        'address' => "Flat 4, Sunrise Apartments\nBaner Road", 'city' => 'Pune', 'pin' => '411045', 'items' => json_encode($lines),
        'note' => '', 'code' => '', 'sub' => $sub, 'disc' => 0, 'ship' => $ship, 'wrap' => 0, 'total' => $sub + $ship,
        'courier' => 'Shiprocket', 'tracking_no' => 'SR123456789', 'tracking_url' => 'https://shiprocket.co/tracking/SR123456789'];
}

switch ($type) {
  case 'shipped': [$subject, $html] = build_shipped($o); $to = $o['email']; break;
  case 'login':   [$subject, $html] = build_login_code('482913', 10); $to = $o['email']; break;
  case 'owner':   [$subject, $html] = build_owner_new_order($o); $to = (string)cfg('owner_email', '(owner email not set)'); break;
  default:        [$subject, $html] = build_order_confirmation($o); $to = $o['email'];
}
$q = fn($t) => '?type=' . $t . ($sample ? '' : '&order=' . (int)$o['id']);

page_start('Email preview', 'emails.php');
?>
<?php if (!$sample): ?><p class="back"><a href="order.php?id=<?= (int)$o['id'] ?>">← Back to <?= e($o['order_no']) ?></a></p><?php endif; ?>
<h1>Email preview</h1>
<p class="muted"><?= $sample ? 'Showing a <b>sample order</b>. Open an order and use its <b>Preview email</b> buttons to see the email with that customer\'s real details.'
  : 'Showing the email for <b>' . e($o['order_no']) . '</b> with this order\'s current details.' ?> Nothing is sent from this page.</p>

<div class="bar">
  <div class="tabs">
    <?php foreach (EMAIL_TYPES as $k => [$label]): ?><a href="<?= e($q($k)) ?>" class="<?= $k === $type ? 'on' : '' ?>"><?= e($label) ?></a><?php endforeach; ?>
  </div>
  <div class="tabs" data-width>
    <a href="#" data-w="640" class="on">Computer</a><a href="#" data-w="380">Phone</a>
  </div>
</div>

<section class="card mailhead">
  <p><span class="muted">Sent</span> <?= e(EMAIL_TYPES[$type][1]) ?></p>
  <p><span class="muted">From</span> The Artful Products &lt;<?= e(cfg('mail_from') ?: 'orders@' . ($_SERVER['HTTP_HOST'] ?? 'localhost')) ?>&gt;</p>
  <p><span class="muted">To</span> <?= e($to ?: '(no email on this order: it would not be sent)') ?></p>
  <p><span class="muted">Subject</span> <b><?= e($subject) ?></b></p>
</section>
<div class="mailframe"><iframe id="mail" title="Email preview" sandbox="allow-same-origin" srcdoc="<?= e($html) ?>"></iframe></div>
<script>
(() => {
  const f = document.getElementById('mail');
  const fit = () => { try { f.style.height = (f.contentDocument.documentElement.scrollHeight + 4) + 'px'; } catch (e) { f.style.height = '900px'; } };
  f.addEventListener('load', fit);
  document.querySelectorAll('[data-w]').forEach(a => a.addEventListener('click', ev => {
    ev.preventDefault(); document.querySelectorAll('[data-w]').forEach(x => x.classList.toggle('on', x === a));
    f.style.width = a.dataset.w + 'px'; setTimeout(fit, 50);
  }));
})();
</script>
<?php page_end();
