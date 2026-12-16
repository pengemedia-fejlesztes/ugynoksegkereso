<?php
// Projekt indítása: saját, teljes képernyős oldal (a téma fejléce és lábléce nélkül), új fülön nyílik
if (!defined('ABSPATH')) exit;
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<?php wp_head(); ?>
</head>
<body class="kb-body">
<div class="kb-app" id="kb-app">
  <header class="kb-top">
    <a class="kb-brand" href="<?php echo esc_url(home_url('/')); ?>"><?php bloginfo('name'); ?></a>
    <div class="kb-title">Projekt indítása<span>Ingyenes · kb. 3 perc · legfeljebb 5 ügynökség válaszol</span></div>
    <a class="kb-close" href="<?php echo esc_url(home_url('/')); ?>" aria-label="Bezárás">×</a>
    <div class="kb-progress" aria-hidden="true"><i id="kb-bar"></i></div>
  </header>
  <main class="kb-main">
    <ol class="kb-steps" id="kb-steps" aria-label="Lépések">
      <li data-s="describe">A projekt</li><li data-s="services">Szolgáltatás</li><li data-s="goals">Célok</li><li data-s="budget">Keret és ütemezés</li>
      <li data-s="company">A céged</li><li data-s="brief">Brief</li><li data-s="agencies">Ügynökségek</li><li data-s="contact">Fiók és küldés</li>
    </ol>
    <section class="kb-chat" aria-live="polite">
      <div class="kb-log" id="kb-log"></div>
      <div class="kb-input" id="kb-input"></div>
    </section>
  </main>
  <noscript><p class="kb-noscript">Az ajánlatkéréshez engedélyezd a JavaScriptet.</p></noscript>
  <input type="text" id="kb-hp" name="website" tabindex="-1" autocomplete="off" aria-hidden="true" class="kb-hp">
</div>
<?php wp_footer(); ?>
</body>
</html>
