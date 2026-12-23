<?php
declare(strict_types=1);
/**
 * Public page for one legal document ($legalKey = 'terms' | 'privacy'), linked from the sign-in page.
 * Anyone can read it without signing in. The Super Admin, when signed in, sees "Edit" (?edit=1) and "Restore default".
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/brand.php';
require_once __DIR__ . '/legal_lib.php';

start_session();
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$me = current_user();
$canEdit = $me && is_super_admin();
$self = $legalKey === 'terms' ? 'terms.php' : 'privacy.php';
$other = $legalKey === 'terms' ? ['privacy.php', 'Data Privacy Notice'] : ['terms.php', 'Terms of Use'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canEdit) { http_response_code(403); exit('Only the Super Admin can edit this page.'); }
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); header("Location: $self?edit=1"); exit; }
    if (isset($_POST['restore'])) {
        legal_save($legalKey, null, (int) $me['id']);
        flash('ok', 'The default text is restored.');
    } else {
        $text = trim((string) ($_POST['text'] ?? ''));
        if (mb_strlen($text) < 50) { flash('bad', 'The text is too short.'); header("Location: $self?edit=1"); exit; }
        legal_save($legalKey, mb_substr($text, 0, 60000), (int) $me['id']);
        flash('ok', 'Saved. Everyone sees the new version at sign-in.');
    }
    header("Location: $self");
    exit;
}

$doc = legal_doc($legalKey);
$editing = $canEdit && isset($_GET['edit']);
$company = brand_company()['name'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($doc['title']) ?> · <?= e($company) ?> HRIS</title>
  <?= brand_head($doc['title'] . ' of the ' . $company . ' Human Resource Information System.') ?>
  <?= theme_head(false) ?>
</head>
<body>
  <main class="auth auth--doc">
    <article class="auth__card legal">
      <a class="legal__back" href="<?= $me ? 'index.php' : 'login.php' ?>">← <?= $me ? 'Back to the HRIS' : 'Back to sign in' ?></a>
      <img class="auth__logo legal__logo" src="<?= e(brand_logo_url(null, true)) ?>" alt="<?= e($company) ?>" width="72" height="72">
      <div class="auth__brand auth__brand--center"><?= e($company) ?> · HRIS</div>
      <h1><?= e($doc['title']) ?></h1>
      <p class="legal__meta"><?= $doc['updated'] ? 'Last updated ' . e(date('F j, Y', strtotime($doc['updated']))) : 'Standard version' ?>
        <?php if ($canEdit && !$editing): ?> · <a href="<?= $self ?>?edit=1">Edit</a><?php endif; ?></p>

      <?php foreach (take_flash() as $f): ?>
        <div class="alert alert--<?= $f['type'] === 'bad' ? 'bad' : 'ok' ?>" role="status"><?= e($f['message']) ?></div>
      <?php endforeach; ?>

      <?php if ($editing): ?>
      <form method="post" action="<?= $self ?>" class="legal__edit">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <p class="small muted">Format: <code>## Heading</code>, <code>- list item</code>, an empty line between paragraphs, <code>**bold**</code>.
          Have the final text reviewed by your Data Protection Officer or counsel.</p>
        <textarea class="input" name="text" rows="24" required><?= e($doc['text']) ?></textarea>
        <div class="legal__actions">
          <button class="btn btn--primary" type="submit">Save</button>
          <a class="btn btn--ghost" href="<?= $self ?>">Cancel</a>
          <?php if ($doc['custom']): ?><button class="btn btn--ghost" type="submit" name="restore" value="1" formnovalidate
            onclick="return confirm('Replace your text with the standard version?')">Restore default</button><?php endif; ?>
        </div>
      </form>
      <?php else: ?>
      <div class="legal__body"><?= legal_render($doc['text']) ?></div>
      <?php endif; ?>

      <p class="legal__foot"><a href="<?= $other[0] ?>"><?= e($other[1]) ?></a> · <a href="<?= $me ? 'index.php' : 'login.php' ?>"><?= $me ? 'HRIS' : 'Sign in' ?></a></p>
    </article>
  </main>
</body>
</html>
