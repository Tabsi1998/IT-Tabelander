<?php
/*
 * IT-Tabelander PDF - Werkbank document layout for Dolibarr
 * Copyright (C) 2026 Fabian Tabelander
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * The price list from Dolibarr's products and services: one section per
 * product category chosen in the setup (in that order), only what is for
 * sale, without 0 € template lines. Placeholder __ITTAB_PREISLISTE__ and,
 * with price segments ("Mehrere Preissegmente", PRODUIT_MULTIPRICES),
 * __ITTAB_PREISLISTE:1__ / :2__ or :PRIVAT / :FIRMA (#205). Prices come from
 * the latest llx_product_price row of the segment.
 *
 * Settings: ITTABPDF_PRICELIST_CATEGORIES (ids, comma separated; sections
 * in the order of the category tree), ITTABPDF_PRICELIST_OTHERS (section for products without one of
 * these categories), ITTABPDF_PRICELIST_DESC (descriptions under the label),
 * ITTABPDF_PRICELIST_AUTO (write the PDFs again when a product changes).
 * ITTABPDF_PRICELIST_CATEGORIES_<segment> overrides the categories for one
 * segment; empty = the general choice. Products of the categories "Rabatte"
 * and "Material" never show unless such a category is chosen on purpose.
 * Extra field ittab_preisanzeige of a product: fest (default), ab,
 * angebot (text instead of a price), nicht (not in the list).
 */
class WerkbankPricelist
{
	const PLACEHOLDER = '__ITTAB_PREISLISTE__';
	/** Pattern of the placeholder with an optional segment (number or name). */
	const PATTERN = '/__ITTAB_PREISLISTE(?::(\d+|PRIVAT|FIRMA))?__/';
	/** Names for the segments. */
	const SEGMENT_NAMES = array('PRIVAT' => 1, 'FIRMA' => 2);
	/** Last parts of category names that stay out of the list by default. */
	const HIDDEN_CATEGORIES = array('rabatte', 'material');

	/**
	 * Product categories, in tree order: id => label (with parents).
	 *
	 * @param DoliDB $db Database
	 * @return array<int,string>
	 */
	public static function categories($db)
	{
		if (!isModEnabled('categorie')) {
			return array();
		}
		require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
		$tag = new Categorie($db);
		$list = array();
		foreach ((array) $tag->get_full_arbo(Categorie::TYPE_PRODUCT) as $row) {
			$list[(int) $row['id']] = (string) $row['fulllabel'];
		}
		return $list;
	}

	/**
	 * Category ids of the sections, in order.
	 *
	 * @param int $segment Price segment, 0 or without own choice = the general choice
	 * @return int[]
	 */
	public static function chosen($segment = 0)
	{
		$text = $segment > 0 ? getDolGlobalString('ITTABPDF_PRICELIST_CATEGORIES_'.(int) $segment) : '';
		if (trim($text) === '') {
			$text = getDolGlobalString('ITTABPDF_PRICELIST_CATEGORIES');
		}
		return array_values(array_unique(array_filter(array_map('intval', explode(',', $text)))));
	}

	/**
	 * Segment number of a placeholder argument: '' (none), 1, 2, PRIVAT, FIRMA.
	 * Without price segments in Dolibarr everything is segment 0 (the normal price).
	 *
	 * @param string $argument Text after the colon
	 * @return int
	 */
	public static function segmentOf($argument)
	{
		$argument = strtoupper(trim((string) $argument));
		if (!self::segmentsOn()) {
			return 0;
		}
		if ($argument === '') {
			return 1;
		}
		return isset(self::SEGMENT_NAMES[$argument]) ? self::SEGMENT_NAMES[$argument] : max(1, (int) $argument);
	}

	/**
	 * @return bool Dolibarr's "Mehrere Preissegmente pro Produkt/Leistung" is on
	 */
	public static function segmentsOn()
	{
		return getDolGlobalInt('PRODUIT_MULTIPRICES') > 0;
	}

	/**
	 * Number of segments Dolibarr offers (PRODUIT_MULTIPRICES_LIMIT).
	 *
	 * @return int
	 */
	public static function segmentCount()
	{
		return self::segmentsOn() ? max(1, getDolGlobalInt('PRODUIT_MULTIPRICES_LIMIT', 1)) : 0;
	}

	/**
	 * The latest price of the products in one segment: product id => row of llx_product_price
	 * (price, price_ttc, price_base_type). Products without a row are missing.
	 *
	 * @param DoliDB $db      Database
	 * @param int    $segment Price level, 0 = none
	 * @return array<int,object>
	 */
	public static function segmentPrices($db, $segment)
	{
		$rows = array();
		if ($segment <= 0) {
			return $rows;
		}
		$resql = $db->query("SELECT rowid, fk_product, price, price_ttc FROM ".MAIN_DB_PREFIX."product_price WHERE price_level = ".((int) $segment)
			." AND entity IN (".getEntity('product_price').") ORDER BY date_price ASC, rowid ASC");
		while ($resql && ($row = $db->fetch_object($resql))) {
			$rows[(int) $row->fk_product] = $row;
		}
		return $rows;
	}

	/**
	 * Whether the extra field "Preisanzeige" of products exists.
	 *
	 * @param DoliDB $db Database
	 * @return bool
	 */
	public static function hasDisplayField($db)
	{
		require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($db);
		$extrafields->fetch_name_optionals_label('product');
		return isset($extrafields->attributes['product']['label']['ittab_preisanzeige']);
	}

	/**
	 * The price list as HTML: <h3> per section, a list of "Label: price per unit".
	 *
	 * @param DoliDB $db      Database
	 * @param int    $segment Price segment (1 = Privat, 2 = Firma), 0 = Dolibarr's normal price
	 * @return string         '' when nothing is for sale
	 */
	public static function html($db, $segment = 0)
	{
		global $langs, $mysoc;
		$langs->loadLangs(array('main', 'products', 'ittabelanderpdf@ittabelanderpdf'));
		if (!self::segmentsOn()) {
			$segment = 0;
		}
		$names = self::categories($db);
		// Sections in the order of the category tree.
		$chosenIds = self::chosen($segment);
		$chosen = array_values(array_intersect(array_keys($names), $chosenIds));
		$withVat = !empty($mysoc->tva_assuj);
		$display = self::hasDisplayField($db);
		$sql = "SELECT p.rowid, p.ref, p.label, p.description, p.price, p.price_ttc, p.fk_unit, p.duration, u.code AS unit_code, u.label AS unit_label"
			.($display ? ", pe.ittab_preisanzeige AS display" : "")
			." FROM ".MAIN_DB_PREFIX."product AS p LEFT JOIN ".MAIN_DB_PREFIX."c_units AS u ON u.rowid = p.fk_unit"
			.($display ? " LEFT JOIN ".MAIN_DB_PREFIX."product_extrafields AS pe ON pe.fk_object = p.rowid" : "")
			." WHERE p.entity IN (".getEntity('product').") AND p.tosell = 1"
			." ORDER BY p.ref";
		$resql = $db->query($sql);
		$prices = self::segmentPrices($db, $segment);
		$products = array();
		while ($resql && ($row = $db->fetch_object($resql))) {
			// The segment's own price; a product without a row in it has none (0), not the other segment's price. Segment 1 falls back to the normal price.
			if ($segment > 0 && (isset($prices[(int) $row->rowid]) || $segment > 1)) {
				$row->price = isset($prices[(int) $row->rowid]) ? (float) $prices[(int) $row->rowid]->price : 0;
				$row->price_ttc = isset($prices[(int) $row->rowid]) ? (float) $prices[(int) $row->rowid]->price_ttc : 0;
			}
			$mode = self::mode(isset($row->display) ? $row->display : '');
			if ($mode === 'nicht' || ($mode !== 'angebot' && (float) $row->price <= 0)) {
				continue;
			}
			$row->mode = $mode;
			$products[(int) $row->rowid] = $row;
		}
		// Categories that stay out unless chosen (Rabatte, Material), with their sub-categories by name only.
		$hidden = array();
		foreach ($names as $id => $full) {
			$parts = explode('>>', $full);
			if (in_array(mb_strtolower(trim(end($parts))), self::HIDDEN_CATEGORIES, true) && !in_array($id, $chosen, true)) {
				$hidden[] = $id;
			}
		}
		$links = array();
		$ids = array_unique(array_merge($chosen, $hidden));
		if ($products && $ids) {
			$resql = $db->query("SELECT fk_categorie, fk_product FROM ".MAIN_DB_PREFIX."categorie_product WHERE fk_categorie IN (".implode(',', array_map('intval', $ids)).")");
			while ($resql && ($row = $db->fetch_object($resql))) {
				$links[(int) $row->fk_categorie][] = (int) $row->fk_product;
			}
		}
		$shown = array();
		foreach ($hidden as $id) {
			foreach (isset($links[$id]) ? $links[$id] : array() as $productId) {
				$shown[$productId] = true;
			}
		}
		$line = function ($row) use ($langs, $withVat) {
			$amount = $withVat ? (float) $row->price_ttc : (float) $row->price;
			if ($row->mode === 'angebot') {
				$value = $langs->trans('WerkbankPricelistOnRequest');
			} else {
				$value = ($row->mode === 'ab' ? $langs->trans('WerkbankPricelistFrom').' ' : '').price($amount, 0, $langs, 1, -1, -1, 'auto').self::per($row, $langs);
			}
			$text = '<strong>'.dol_escape_htmltag(trim((string) $row->label)).'</strong>: '.$value;
			$description = trim(dol_string_nohtmltag((string) $row->description, 1));
			if (getDolGlobalInt('ITTABPDF_PRICELIST_DESC') && $description !== '') {
				$text .= '<br>'.dol_escape_htmltag($description, 0, 1);
			}
			return '<li>'.$text.'</li>';
		};
		$out = '';
		foreach ($chosen as $id) {
			$items = '';
			foreach ($products as $productId => $row) {
				if (in_array($productId, isset($links[$id]) ? $links[$id] : array(), true) && !isset($shown[$productId])) {
					$items .= $line($row);
					$shown[$productId] = true;
				}
			}
			if ($items !== '') {
				// The last part of "Parent >> Child" names the section.
				$parts = explode('>>', $names[$id]);
				$out .= '<h3>'.dol_escape_htmltag(trim(end($parts))).'</h3><ul>'.$items.'</ul>';
			}
		}
		// Without one of the chosen categories: own section, or all when none is chosen.
		if (!$chosen || getDolGlobalInt('ITTABPDF_PRICELIST_OTHERS')) {
			$items = '';
			foreach ($products as $productId => $row) {
				if (!isset($shown[$productId])) {
					$items .= $line($row);
				}
			}
			if ($items !== '') {
				$out .= ($chosen ? '<h3>'.$langs->trans('WerkbankPricelistOthers').'</h3>' : '').'<ul>'.$items.'</ul>';
			}
		}
		return $out;
	}

	/**
	 * Saleable products that miss the price of a segment: with price segments on,
	 * a price of 0 in segment 2 and up while segment 1 has one (a forgotten
	 * company price). Products shown as "laut Angebot" or "nicht in Preisliste" are fine.
	 *
	 * @param DoliDB $db Database
	 * @return string[]  References
	 */
	public static function forgottenPrices($db)
	{
		$found = array();
		if (self::segmentCount() < 2) {
			return $found;
		}
		$display = self::hasDisplayField($db);
		$resql = $db->query("SELECT p.rowid, p.ref, p.price".($display ? ", pe.ittab_preisanzeige AS display" : "")." FROM ".MAIN_DB_PREFIX."product AS p"
			.($display ? " LEFT JOIN ".MAIN_DB_PREFIX."product_extrafields AS pe ON pe.fk_object = p.rowid" : "")
			." WHERE p.entity IN (".getEntity('product').") AND p.tosell = 1 ORDER BY p.ref");
		$products = array();
		while ($resql && ($row = $db->fetch_object($resql))) {
			if (in_array(self::mode(isset($row->display) ? $row->display : ''), array('fest', 'ab'), true)) {
				$products[(int) $row->rowid] = $row;
			}
		}
		$first = self::segmentPrices($db, 1);
		for ($level = 2; $level <= self::segmentCount(); $level++) {
			$rows = self::segmentPrices($db, $level);
			foreach ($products as $id => $row) {
				$one = isset($first[$id]) ? (float) $first[$id]->price : (float) $row->price;
				$other = isset($rows[$id]) ? (float) $rows[$id]->price : 0;
				if ($one > 0 && $other <= 0) {
					$found[$row->ref] = $row->ref;
				}
			}
		}
		return array_values($found);
	}

	/**
	 * Product categories with saleable products that appear in no list
	 * (neither the general choice nor one of the segments); Rabatte and
	 * Material are meant to stay out and not reported.
	 *
	 * @param DoliDB $db Database
	 * @return string[]  Category labels
	 */
	public static function unlistedCategories($db)
	{
		$names = self::categories($db);
		$listed = self::chosen(0);
		for ($level = 1; $level <= self::segmentCount(); $level++) {
			$listed = array_merge($listed, self::chosen($level));
		}
		$missing = array();
		$resql = $db->query("SELECT DISTINCT cp.fk_categorie FROM ".MAIN_DB_PREFIX."categorie_product AS cp"
			." INNER JOIN ".MAIN_DB_PREFIX."product AS p ON p.rowid = cp.fk_product WHERE p.tosell = 1 AND p.entity IN (".getEntity('product').")");
		while ($resql && ($row = $db->fetch_object($resql))) {
			$id = (int) $row->fk_categorie;
			if (!isset($names[$id]) || in_array($id, $listed, true)) {
				continue;
			}
			$parts = explode('>>', $names[$id]);
			$last = trim(end($parts));
			if (!in_array(mb_strtolower($last), self::HIDDEN_CATEGORIES, true)) {
				$missing[] = $last;
			}
		}
		return $missing;
	}

	/**
	 * Display mode of a product from its extra field.
	 *
	 * @param string $value Value of ittab_preisanzeige
	 * @return string       fest, ab, angebot or nicht
	 */
	public static function mode($value)
	{
		$value = mb_strtolower(trim((string) $value));
		$map = array('ab' => 'ab', 'angebot' => 'angebot', 'laut angebot' => 'angebot', 'nicht' => 'nicht', 'nicht in preisliste' => 'nicht');
		return isset($map[$value]) ? $map[$value] : 'fest';
	}

	/**
	 * Price of one product in a segment, formatted, for __ITTAB_PREIS:<REF>:<segment>__.
	 *
	 * @param DoliDB $db      Database
	 * @param int    $productId Product id
	 * @param float  $price   Normal price (HT)
	 * @param float  $priceTtc Normal price with VAT
	 * @param int    $segment Segment, 0 = normal price
	 * @return float[]        array(price, price_ttc)
	 */
	public static function priceIn($db, $productId, $price, $priceTtc, $segment)
	{
		if ($segment > 0 && self::segmentsOn()) {
			$rows = self::segmentPrices($db, $segment);
			if (isset($rows[$productId])) {
				return array((float) $rows[$productId]->price, (float) $rows[$productId]->price_ttc);
			}
		}
		return array((float) $price, (float) $priceTtc);
	}

	/**
	 * " pro Stunde", " pro Monat": the unit, or the duration of a service; nothing for pieces.
	 *
	 * @param object    $row   Product row
	 * @param Translate $langs Language
	 * @return string
	 */
	private static function per($row, $langs)
	{
		// Time units of Dolibarr's dictionary "Units"; pieces show nothing, others "pro <unit>" (e.g. km).
		$units = array('MI' => 'WerkbankPricelistPerMinute', 'H' => 'WerkbankPricelistPerHour', 'D' => 'WerkbankPricelistPerDay',
			'W' => 'WerkbankPricelistPerWeek', 'MO' => 'WerkbankPricelistPerMonth', 'Y' => 'WerkbankPricelistPerYear');
		$code = strtoupper((string) $row->unit_code);
		if (isset($units[$code])) {
			return ' '.$langs->trans($units[$code]);
		}
		if ($code !== '' && !in_array($code, array('P', 'PCE', 'U', 'SET'), true)) {
			return ' '.$langs->trans('WerkbankPricelistPer', $langs->trans((string) $row->unit_label));
		}
		// A service with a duration of one unit (1h, 1m, 1y).
		if (preg_match('/^1([hdwmy])$/i', trim((string) $row->duration), $match)) {
			$map = array('h' => 'H', 'd' => 'D', 'w' => 'W', 'm' => 'MO', 'y' => 'Y');
			return ' '.$langs->trans($units[$map[strtolower($match[1])]]);
		}
		return '';
	}

	/**
	 * Whether a text has placeholders that depend on prices.
	 *
	 * @param string $html Text
	 * @return bool
	 */
	public static function usesPrices($html)
	{
		return self::usesList($html) || strpos((string) $html, '__ITTAB_PREIS:') !== false;
	}

	/**
	 * Whether a text has a price list placeholder (with or without segment).
	 *
	 * @param string $html Text
	 * @return bool
	 */
	public static function usesList($html)
	{
		return (bool) preg_match(self::PATTERN, (string) $html);
	}

	/**
	 * Write the PDFs of the released general documents with price
	 * placeholders again (Stand today, the archive keeps the version's file).
	 *
	 * @param DoliDB $db   Database
	 * @param User   $user User
	 * @return int         PDFs written, -1 when one failed
	 */
	public static function refresh($db, $user)
	{
		require_once __DIR__.'/werkbankdoc.class.php';
		$store = new WerkbankDoc($db);
		$count = 0;
		$failed = false;
		foreach ($store->all(array('released' => 1)) as $doc) {
			if ($doc->kind === 'customer') {
				continue;
			}
			$record = $store->asRecord($doc);
			if (!$record || !self::usesPrices($record->answer)) {
				continue;
			}
			if ($store->writePdf($doc, $user, false) !== '') {
				$count++;
			} else {
				$failed = true;
				dol_syslog('ittabelanderpdf: price list '.$doc->slug.': '.$store->error, LOG_WARNING);
			}
		}
		return $failed ? -1 : $count;
	}
}
