<?php
/*
 * The price list from the products, in the disposable Dolibarr of
 * scripts/dev_dolibarr.py (after "unterlagen"):
 *
 *   php pricelist.php run   sections per category, only for sale and above 0 €, units,
 *                           a document with the placeholders, written again on a price change
 *
 * Never run against a real Dolibarr.
 */

require __DIR__.'/bootstrap.php';

$stage = $argv[1] ?? '';
$admin = rt_admin($db);
$user = $admin;
$GLOBALS['user'] = $admin;
$langs->setDefaultLang('de_DE');
$langs->loadLangs(array('main', 'ittabelanderpdf@ittabelanderpdf'));
if ($stage !== 'run') {
	rt_fail('unknown stage '.$stage);
}
rt_modules(array('modCategorie', 'modProduct', 'modService'));

require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
dol_include_once('/ittabelanderpdf/class/werkbankpricelist.class.php');
dol_include_once('/ittabelanderpdf/class/werkbankdoc.class.php');
dol_include_once('/ittabelanderpdf/class/werkbankvars.class.php');
dol_include_once('/ittabelanderpdf/class/werkbankunterlagen.class.php');

$checks = array();
$check = function ($name, $ok, $detail = '') use (&$checks) {
	$checks[] = array('check' => $name, 'ok' => (bool) $ok, 'detail' => $detail);
};

$category = function ($label) use ($db, $admin) {
	$id = (int) rt_value($db, "SELECT rowid FROM ".MAIN_DB_PREFIX."categorie WHERE type = 0 AND label = '".$db->escape($label)."'");
	if ($id) {
		return $id;
	}
	$tag = new Categorie($db);
	$tag->label = $label;
	$tag->type = Categorie::TYPE_PRODUCT;
	if ($tag->create($admin) <= 0) {
		rt_fail('category: '.$tag->error);
	}
	return (int) $tag->id;
};
$hours = (int) rt_value($db, "SELECT rowid FROM ".MAIN_DB_PREFIX."c_units WHERE code = 'H'");
$product = function ($ref, $label, $price, array $extra = array()) use ($db, $admin) {
	$item = new Product($db);
	if ($item->fetch(0, $ref) <= 0) {
		$item->ref = $ref;
		$item->label = $label;
		$item->type = Product::TYPE_SERVICE;
		$item->price = $price;
		$item->price_base_type = 'HT';
		$item->status = isset($extra['tosell']) ? $extra['tosell'] : 1;
		$item->status_buy = 0;
		$item->fk_unit = isset($extra['unit']) ? $extra['unit'] : null;
		$item->duration_value = isset($extra['duration']) ? 1 : 0;
		$item->duration_unit = isset($extra['duration']) ? $extra['duration'] : '';
		if ($item->create($admin) <= 0) {
			rt_fail('product '.$ref.': '.$item->error);
		}
	}
	return $item;
};

$repair = $category('PL Reparatur');
$hosting = $category('PL Hosting');
$unused = $category('PL Nicht gewählt');
$diag = $product('PL-DIAG', 'Fehlerdiagnose', 29);
$hour = $product('PL-STD', 'Werkstattstunde', 45, array('unit' => $hours));
$month = $product('PL-HOST', 'Webhosting', 9.9, array('duration' => 'm'));
$zero = $product('PL-FEST', 'Festpreis-Vorlage', 0);
$off = $product('PL-ALT', 'Nicht mehr im Verkauf', 10, array('tosell' => 0));
$loose = $product('PL-LOSE', 'Ohne Kategorie', 5);
foreach (array(array($repair, $diag), array($repair, $hour), array($hosting, $month), array($repair, $zero), array($repair, $off), array($unused, $loose)) as $pair) {
	$tag = new Categorie($db);
	$tag->fetch($pair[0]);
	if (!rt_value($db, "SELECT fk_product FROM ".MAIN_DB_PREFIX."categorie_product WHERE fk_categorie = ".$pair[0]." AND fk_product = ".((int) $pair[1]->id))) {
		$tag->add_type($pair[1], Categorie::TYPE_PRODUCT);
	}
}
rt_const($db, 'ITTABPDF_PRICELIST_CATEGORIES', $hosting.','.$repair);
rt_const($db, 'ITTABPDF_PRICELIST_OTHERS', '0');
rt_const($db, 'ITTABPDF_PRICELIST_DESC', '0');
rt_const($db, 'ITTABPDF_PRICELIST_AUTO', '1');

// 1. The list itself.
$html = WerkbankPricelist::html($db);
$check('a section per chosen category, in tree order', strpos($html, '<h3>PL Reparatur</h3>') !== false && strpos($html, '<h3>PL Hosting</h3>') !== false
	&& strpos($html, 'PL Nicht gewählt') === false, strip_tags($html));
$check('only for sale and above 0 €', strpos($html, 'Fehlerdiagnose') !== false && strpos($html, 'Festpreis-Vorlage') === false && strpos($html, 'Nicht mehr im Verkauf') === false
	&& strpos($html, 'Ohne Kategorie') === false);
$check('prices with their unit', preg_match('/Werkstattstunde<\/strong>: 45,00 .{1,8} pro Stunde/u', $html) && preg_match('/Webhosting<\/strong>: 9,90 .{1,8} pro Monat/u', $html)
	&& preg_match('/Fehlerdiagnose<\/strong>: 29,00 [^<]*<\/li>/u', $html), strip_tags($html));
rt_const($db, 'ITTABPDF_PRICELIST_OTHERS', '1');
$others = WerkbankPricelist::html($db);
$check('products without a chosen category in their own section', strpos($others, 'Weitere Leistungen</h3>') !== false
	&& strpos($others, 'Ohne Kategorie') > strpos($others, 'Weitere Leistungen</h3>'), strip_tags($others));
rt_const($db, 'ITTABPDF_PRICELIST_OTHERS', '0');
$check('the list passes the WAF', !preg_match('/<style|<svg|data:|\son[a-z]+=/i', $html));

// 2. A document with the placeholders: filled, "Stand" today, PDF written.
$text = '<p>Alle Preise in Euro.</p><p>__ITTAB_PREISLISTE__</p><p>Die Diagnose kostet __ITTAB_PREIS:PL-DIAG__.</p><p>Von __ITTAB_FIRMA_NAME__, Stand __ITTAB_DATUM__.</p>';
$filled = WerkbankVars::fill($text, WerkbankVars::values($db, null));
$check('placeholders of a general document are filled', WerkbankVars::left($filled) === array() && strpos($filled, '<p><h3') === false && strpos($filled, 'Die Diagnose kostet 29,00') !== false
	&& strpos($filled, (string) $mysoc->name) !== false, $filled);
$store = new WerkbankDoc($db);
$existing = $store->bySlug('preisliste-test');
$docId = $store->save($existing ? (int) $existing->rowid : 0, array('slug' => 'preisliste-test', 'title' => 'Preisliste Test', 'kind' => 'internal', 'public' => 0,
	'text' => $text, 'position' => 98), $admin);
$store->release($docId, 'Test', $admin);
$doc = $store->get($docId);
$pdf = WerkbankUnterlagen::dir().'/preisliste-test.pdf';
$archive = WerkbankUnterlagen::dir().'/Archiv/preisliste-test-v'.((int) $doc->version).'.pdf';
$check('released: PDF and archive copy', is_file($pdf) && is_file($archive));
@mkdir('/tmp/ittpdf-out', 0777, true);
copy($pdf, '/tmp/ittpdf-out/preisliste.pdf');

// 3. A price change writes the PDF again; the archive keeps the released version.
$before = md5_file($pdf);
$archived = md5_file($archive);
sleep(1);
$diag->updatePrice(32, 'HT', $admin);
clearstatcache();
$check('a price change writes the PDF again', md5_file($pdf) !== $before && strpos(WerkbankPricelist::html($db), '32,00') !== false);
$check('the archive copy stays', md5_file($archive) === $archived);
rt_const($db, 'ITTABPDF_PRICELIST_AUTO', '0');
$before = md5_file($pdf);
sleep(1);
$diag->updatePrice(29, 'HT', $admin);
clearstatcache();
$check('switched off: nothing is written', md5_file($pdf) === $before);
rt_const($db, 'ITTABPDF_PRICELIST_AUTO', '1');
$check('the button writes it again', WerkbankPricelist::refresh($db, $admin) >= 1 && md5_file($pdf) !== $before);
$tag = new Categorie($db);
$tag->fetch($hosting);
$tag->del_type($month, Categorie::TYPE_PRODUCT);
$check('taking a product out of a category moves it', strpos(WerkbankPricelist::html($db), 'PL Hosting') === false);
$tag->add_type($month, Categorie::TYPE_PRODUCT);

// 4. Price segments (#205): Segment 1 = Privat, 2 = Firma.
require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
$extra = new ExtraFields($db);
if (!WerkbankPricelist::hasDisplayField($db)) {
	$extra->addExtraField('ittab_preisanzeige', 'WerkbankExtraPriceDisplay', 'select', 102, '', 'product', 0, 0, 'fest',
		array('options' => array('fest' => 'fest', 'ab' => 'ab', 'angebot' => 'laut Angebot', 'nicht' => 'nicht in Preisliste')), 1, '', '1', '', '', '', 'ittabelanderpdf@ittabelanderpdf', 'isModEnabled("ittabelanderpdf")');
}
$check('the extra field "Preisanzeige" exists', WerkbankPricelist::hasDisplayField($db));
$display = function ($item, $value) use ($db, $admin) {
	$item->fetch($item->id);
	$item->array_options['options_ittab_preisanzeige'] = $value;
	$item->insertExtraFields();
};
$rabatte = $category('Rabatte');
$rab = $product('PL-RAB', 'Treuerabatt', 5);
$tag = new Categorie($db);
$tag->fetch($rabatte);
$tag->add_type($rab, Categorie::TYPE_PRODUCT);
$from = $product('PL-AB', 'Netzwerk-Einrichtung', 390);
$quote = $product('PL-ANG', 'Zuschlag nach Aufwand', 0);
$hidden = $product('PL-NICHT', 'Nur intern', 80);
$forgot = $product('PL-VERGESSEN', 'Ohne Firmenpreis', 15);
foreach (array($from, $quote, $hidden, $forgot) as $item) {
	$tag = new Categorie($db);
	$tag->fetch($repair);
	$tag->add_type($item, Categorie::TYPE_PRODUCT);
}
$display($from, 'ab');
$display($quote, 'angebot');
$display($hidden, 'nicht');
rt_const($db, 'PRODUIT_MULTIPRICES', '1');
rt_const($db, 'PRODUIT_MULTIPRICES_LIMIT', '2');
$levels = array(array($diag, 29, 49), array($from, 390, 590), array($hidden, 80, 80), array($forgot, 15, 0), array($month, 9.9, 12), array($hour, 45, 60), array($rab, 5, 5));
foreach ($levels as $entry) {
	$entry[0]->updatePrice($entry[1], 'HT', $admin, '', 0, 1);
	if ($entry[2] > 0) {
		$entry[0]->updatePrice($entry[2], 'HT', $admin, '', 0, 2);
	}
}
// A later price row of a segment replaces the earlier one.
$diag->updatePrice(30, 'HT', $admin, '', 0, 1);
$diag->updatePrice(49, 'HT', $admin, '', 0, 2);
$private = WerkbankPricelist::html($db, WerkbankPricelist::segmentOf('PRIVAT'));
$company = WerkbankPricelist::html($db, WerkbankPricelist::segmentOf('2'));
$check('the right price per list', preg_match('/Fehlerdiagnose<\/strong>: 30,00 /u', $private) && preg_match('/Fehlerdiagnose<\/strong>: 49,00 /u', $company)
	&& preg_match('/Webhosting<\/strong>: 9,90 [^<]*pro Monat/u', $private) && preg_match('/Webhosting<\/strong>: 12,00 [^<]*pro Monat/u', $company), strip_tags($private).' | '.strip_tags($company));
$check('"ab" shows "ab 390,00 €", per segment', preg_match('/Netzwerk-Einrichtung<\/strong>: ab 390,00 /u', $private) && preg_match('/Netzwerk-Einrichtung<\/strong>: ab 590,00 /u', $company));
$check('"laut Angebot" shows the text instead of a price', preg_match('/Zuschlag nach Aufwand<\/strong>: laut Angebot<\/li>/u', $private) && strpos($company, 'laut Angebot') !== false);
$check('"nicht in Preisliste" and discounts never show', strpos($private.$company, 'Nur intern') === false && strpos($private.$company, 'Treuerabatt') === false);
$check('a product without a company price is not in the company list', strpos($company, 'Ohne Firmenpreis') === false && strpos($private, 'Ohne Firmenpreis') !== false);
$check('a forgotten company price is found', in_array('PL-VERGESSEN', WerkbankPricelist::forgottenPrices($db), true) && !in_array('PL-NICHT', WerkbankPricelist::forgottenPrices($db), true));
rt_const($db, 'ITTABPDF_PRICELIST_CATEGORIES_2', (string) $repair);
$only = WerkbankPricelist::html($db, 2);
$check('categories per list', strpos($only, 'PL Hosting') === false && strpos($only, 'PL Reparatur') !== false && strpos(WerkbankPricelist::html($db, 1), 'PL Hosting') !== false);
rt_const($db, 'ITTABPDF_PRICELIST_CATEGORIES_2', '');
$check('Rabatte stay out of the report', !in_array('Rabatte', WerkbankPricelist::unlistedCategories($db), true));
rt_const($db, 'ITTABPDF_PRICELIST_CATEGORIES', (string) $hosting);
$check('a category in no list is reported', in_array('PL Reparatur', WerkbankPricelist::unlistedCategories($db), true));
rt_const($db, 'ITTABPDF_PRICELIST_CATEGORIES', $hosting.','.$repair);
$text = '<p>__ITTAB_PREISLISTE:PRIVAT__</p><p>__ITTAB_PREISLISTE:FIRMA__</p><p>Privat __ITTAB_PREIS:PL-DIAG:1__, Firma __ITTAB_PREIS:PL-DIAG:2__, normal __ITTAB_PREIS:PL-DIAG__.</p>';
$filled = WerkbankVars::fill($text, WerkbankVars::values($db, null));
$check('placeholders with a segment are filled', WerkbankVars::left($filled) === array() && strpos($filled, 'Privat 30,00') !== false && strpos($filled, 'Firma 49,00') !== false
	&& strpos($filled, '<p><h3') === false, $filled);
$plain = WerkbankVars::fill('<p>__ITTAB_PREISLISTE__</p>', WerkbankVars::values($db, null));
$check('without a segment the list is segment 1', preg_match('/Fehlerdiagnose<\/strong>: 30,00 /u', $plain), $plain);
// The two documents as the module ships them: PDFs written, the segment price change writes them again.
foreach (array('privat' => 1, 'firma' => 2) as $name => $level) {
	$doc = $store->bySlug('preisliste-'.$name);
	$id = $store->save($doc ? (int) $doc->rowid : 0, array('slug' => 'preisliste-'.$name, 'title' => 'Preisliste '.($level === 1 ? 'Privatkunden' : 'Firmenkunden'), 'kind' => 'internal', 'public' => 0,
		'text' => '<p>Alle Preise in Euro.</p><p>__ITTAB_PREISLISTE:'.$level.'__</p><p>Stand: __ITTAB_DATUM__</p>', 'position' => 96 + $level), $admin);
	$store->release($id, 'Test', $admin);
	$file = WerkbankUnterlagen::dir().'/preisliste-'.$name.'.pdf';
	$check('PDF of the '.$name.' list', is_file($file));
	copy($file, '/tmp/ittpdf-out/preisliste-'.$name.'.pdf');
}
$companyPdf = WerkbankUnterlagen::dir().'/preisliste-firma.pdf';
$before = md5_file($companyPdf);
sleep(1);
$diag->updatePrice(55, 'HT', $admin, '', 0, 2);
clearstatcache();
$check('a price change in a segment writes the lists again', md5_file($companyPdf) !== $before);
$diag->updatePrice(49, 'HT', $admin, '', 0, 2);
// Without segments everything is as before.
rt_const($db, 'PRODUIT_MULTIPRICES', '0');
$off = WerkbankPricelist::html($db, 2);
$check('without segments the normal price counts', WerkbankPricelist::segmentOf('FIRMA') === 0 && preg_match('/Fehlerdiagnose<\/strong>: \d+,00 /u', $off) && strpos($off, 'Ohne Firmenpreis') !== false);

$failed = array_values(array_filter($checks, function ($entry) {
	return !$entry['ok'];
}));
echo json_encode(array('checks' => $checks, 'failed' => count($failed), 'doc' => $docId)), "\n";
exit(0);
