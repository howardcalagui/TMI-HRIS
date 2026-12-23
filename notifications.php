<?php
/** notifications.php — the signed-in user's notifications (tardiness memos, acknowledgements, …). Opening one marks it read. */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/notify.php';

$user = require_login();
ensure_permissions();
$uid = (int) $user['id'];
$db = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('notifications.php'); }
    $id = post_id('id');
    if (($_POST['op'] ?? '') === 'open' && $id) {
        $n = $db->query("SELECT link FROM notifications WHERE id = $id AND user_id = $uid")->fetch_assoc();
        $db->query("UPDATE notifications SET read_at = COALESCE(read_at, NOW()) WHERE id = $id AND user_id = $uid");
        $link = (string) ($n['link'] ?? '');
        redirect($link !== '' && preg_match('/^[a-z_]+\.php(\?[^\s]*)?$/', $link) ? $link : 'notifications.php');
    }
    if (($_POST['op'] ?? '') === 'all') $db->query("UPDATE notifications SET read_at = NOW() WHERE user_id = $uid AND read_at IS NULL");
    redirect('notifications.php');
}

$rows = my_notifications($uid, 100);
$unread = count(array_filter($rows, fn ($r) => !$r['read_at']));
layout_start('Notifications', 'notifications');
?>
<section class="page-head"><div><h1>Notifications</h1><p class="muted"><?= $unread ? "$unread new" : 'All caught up' ?></p></div>
  <?php if ($unread): ?><?= ui_post_button('notifications.php', ['op' => 'all'], 'Mark all as read', 'btn btn--ghost') ?><?php endif; ?></section>
<section class="panel">
  <?php if (!$rows): ?><p class="empty">No notifications yet.</p><?php else: ?>
  <ul class="notif-list">
    <?php foreach ($rows as $n): ?>
      <li class="notif<?= $n['read_at'] ? '' : ' is-new' ?>">
        <form method="post" action="notifications.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="open"><input type="hidden" name="id" value="<?= (int) $n['id'] ?>">
          <button type="submit" class="notif__btn" data-no-icon><span class="notif__icon"><?= icon(str_starts_with($n['type'], 'attendance_memo') ? 'alert-triangle' : 'bell') ?></span>
            <span class="notif__text"><strong><?= e($n['title']) ?></strong><?php if ($n['body']): ?><span><?= e($n['body']) ?></span><?php endif; ?>
              <small><?= e(fmt_date($n['created_at'], 'M j, Y g:i A')) ?></small></span></button></form></li>
    <?php endforeach; ?>
  </ul><?php endif; ?>
</section>
<?php layout_end();
