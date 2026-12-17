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

require_once __DIR__.'/werkbankunterlagen.class.php';

/**
 * Company documents and legal texts (Unterlagen) as the module's own object:
 * a working draft per document and released versions that never change.
 * Releasing writes the PDF into the Unterlagen folder of the ECM and keeps a
 * copy per version in its "Archiv" subfolder, so the version a customer got
 * can always be shown.
 */
class WerkbankDoc
{
	/** Kinds: legal text (may be public), internal document, template per customer. */
	const KINDS = array('legal', 'internal', 'customer');

	/** Text blocks for the module and the website, never sent to customers (default of "sendable"). */
	const NOT_SENDABLE = array('geraeteannahme-bausteine', 'qs-checklisten', 'impressum-ergaenzung');

	/** @var DoliDB */
	private $db;

	/** @var string */
	public $error = '';

	/**
	 * @param DoliDB $db Database
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	// ------------------------------------------------------------ reading

	/**
	 * @param array<string,mixed> $filter kind, public (1), released (1)
	 * @return array<int,object> Documents of the current entity
	 */
	public function all(array $filter = array())
	{
		global $conf;
		$where = array("entity = ".((int) $conf->entity));
		if (!empty($filter['kind'])) {
			$where[] = "kind = '".$this->db->escape((string) $filter['kind'])."'";
		}
		if (!empty($filter['public'])) {
			$where[] = "public = 1";
		}
		if (!empty($filter['released'])) {
			$where[] = "version > 0";
		}
		return $this->rows("SELECT * FROM ".MAIN_DB_PREFIX."ittabpdf_doc WHERE ".implode(' AND ', $where)." ORDER BY position, title");
	}

	/**
	 * @param int $id Document
	 * @return object|null
	 */
	public function get($id)
	{
		global $conf;
		$rows = $this->rows("SELECT * FROM ".MAIN_DB_PREFIX."ittabpdf_doc WHERE rowid = ".((int) $id)." AND entity = ".((int) $conf->entity));
		return $rows ? $rows[0] : null;
	}

	/**
	 * @param string $slug File name without .pdf
	 * @return object|null
	 */
	public function bySlug($slug)
	{
		global $conf;
		$rows = $this->rows("SELECT * FROM ".MAIN_DB_PREFIX."ittabpdf_doc WHERE slug = '".$this->db->escape((string) $slug)."' AND entity = ".((int) $conf->entity));
		return $rows ? $rows[0] : null;
	}

	/**
	 * Released versions, newest first.
	 *
	 * @param int $id Document
	 * @return array<int,object>
	 */
	public function versions($id)
	{
		return $this->rows("SELECT v.*, u.firstname, u.lastname, u.login FROM ".MAIN_DB_PREFIX."ittabpdf_docversion AS v"
			." LEFT JOIN ".MAIN_DB_PREFIX."user AS u ON u.rowid = v.fk_user WHERE v.fk_doc = ".((int) $id)." ORDER BY v.version DESC");
	}

	/**
	 * One released version (0 = the latest).
	 *
	 * @param int $id      Document
	 * @param int $version Version number
	 * @return object|null
	 */
	public function version($id, $version = 0)
	{
		$rows = $this->rows("SELECT * FROM ".MAIN_DB_PREFIX."ittabpdf_docversion WHERE fk_doc = ".((int) $id)
			.($version > 0 ? " AND version = ".((int) $version) : "")." ORDER BY version DESC");
		return $rows ? $rows[0] : null;
	}

	/**
	 * The latest released text of a document, in the shape the PDF builders
	 * take (question, answer, array_options with the file name, tms).
	 *
	 * @param object      $doc     Document
	 * @param object|null $version Version, null = latest
	 * @return object|null
	 */
	public function asRecord($doc, $version = null)
	{
		$version = $version ?: $this->version((int) $doc->rowid);
		if (!$version) {
			return null;
		}
		$record = new stdClass();
		$record->id = (int) $doc->rowid;
		$record->element = 'ittabpdf_doc';
		$record->table_element = 'ittabpdf_doc';
		$record->entity = (int) $doc->entity;
		$record->ref = (string) $doc->slug;
		$record->question = (string) $version->title;
		$record->answer = (string) $version->text;
		$record->status = 1;
		$record->tms = $this->db->jdate($version->date_release);
		$record->array_options = array('options_ittab_slug' => (string) $doc->slug);
		return $record;
	}

	// ------------------------------------------------------------ writing

	/**
	 * Create ($id 0) or change the draft of a document.
	 *
	 * @param int                 $id     Document or 0
	 * @param array<string,mixed> $values slug, title, kind, public, text, position
	 * @param User                $user   User
	 * @return int                        Id, -1 on error
	 */
	public function save($id, array $values, $user)
	{
		global $conf;
		$title = trim((string) $values['title']);
		$slug = WerkbankUnterlagen::slugify((string) (trim((string) $values['slug']) !== '' ? $values['slug'] : $title));
		if ($title === '' || $slug === '') {
			$this->error = 'ErrorFieldRequired';
			return -1;
		}
		$other = $this->bySlug($slug);
		if ($other && (int) $other->rowid !== (int) $id) {
			$this->error = 'WerkbankDocSlugTaken';
			return -1;
		}
		$kind = in_array($values['kind'], self::KINDS, true) ? $values['kind'] : 'internal';
		$fields = array(
			'slug' => "'".$this->db->escape($slug)."'",
			'title' => "'".$this->db->escape(dol_trunc($title, 255, 'right', 'UTF-8', 1))."'",
			'kind' => "'".$this->db->escape($kind)."'",
			// Only legal texts go to the website.
			'public' => $kind === 'legal' && !empty($values['public']) ? 1 : 0,
			// Not given (import, takeover): may be sent unless it is a text block for the module or the website.
			'sendable' => array_key_exists('sendable', $values) ? (empty($values['sendable']) ? 0 : 1)
				: (in_array($slug, self::NOT_SENDABLE, true) ? 0 : 1),
			'text' => "'".$this->db->escape((string) $values['text'])."'",
			'changed' => 1,
			'position' => (int) (isset($values['position']) ? $values['position'] : 0),
			'fk_user_modif' => (int) $user->id,
		);
		if ($id > 0) {
			$current = $this->get($id);
			if (!$current) {
				$this->error = 'WerkbankDocUnknown';
				return -1;
			}
			// Unchanged text and title after a release: still released as it is.
			$version = $this->version($id);
			if ($version && (string) $version->text === (string) $values['text'] && (string) $version->title === $title) {
				$fields['changed'] = 0;
			}
			if (!array_key_exists('sendable', $values)) {
				unset($fields['sendable']);
			}
			$set = array();
			foreach ($fields as $column => $literal) {
				$set[] = $column." = ".$literal;
			}
			if (!$this->db->query("UPDATE ".MAIN_DB_PREFIX."ittabpdf_doc SET ".implode(', ', $set)." WHERE rowid = ".((int) $id)." AND entity = ".((int) $conf->entity))) {
				return $this->fail();
			}
			// A template per customer has no general PDF (it would go out blank).
			if ($kind === 'customer') {
				$this->removeBlank($this->get($id), $user);
			}
			return (int) $id;
		}
		$fields = array('entity' => (int) $conf->entity, 'date_creation' => "'".$this->db->idate(dol_now())."'",
			'fk_km' => !empty($values['fk_km']) ? (int) $values['fk_km'] : 'NULL') + $fields;
		return $this->db->query("INSERT INTO ".MAIN_DB_PREFIX."ittabpdf_doc (".implode(', ', array_keys($fields)).") VALUES (".implode(', ', $fields).")")
			? (int) $this->db->last_insert_id(MAIN_DB_PREFIX.'ittabpdf_doc') : $this->fail();
	}

	/**
	 * Release the draft as a new version: it never changes again. Legal texts
	 * and internal documents get their PDF in the Unterlagen folder and an
	 * archived copy; templates per customer only get the version.
	 *
	 * @param int      $id   Document
	 * @param string   $note What changed
	 * @param User     $user User
	 * @param int|null $date Date of the release ("Stand"), null = now
	 * @return int           Version number, -1 on error
	 */
	public function release($id, $note, $user, $date = null)
	{
		$doc = $this->get($id);
		if (!$doc) {
			$this->error = 'WerkbankDocUnknown';
			return -1;
		}
		if (trim(strip_tags((string) $doc->text)) === '') {
			$this->error = 'WerkbankDocEmpty';
			return -1;
		}
		$number = (int) $doc->version + 1;
		$date = $date ?: dol_now();
		$this->db->begin();
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."ittabpdf_docversion (fk_doc, version, title, text, date_release, note, fk_user) VALUES ("
			.((int) $doc->rowid).", ".$number.", '".$this->db->escape((string) $doc->title)."', '".$this->db->escape((string) $doc->text)."',"
			." '".$this->db->idate($date)."', '".$this->db->escape(dol_trunc(trim((string) $note), 255, 'right', 'UTF-8', 1))."', ".((int) $user->id).")";
		if (!$this->db->query($sql)
			|| !$this->db->query("UPDATE ".MAIN_DB_PREFIX."ittabpdf_doc SET version = ".$number.", changed = 0, date_release = '".$this->db->idate($date)."'"
				." WHERE rowid = ".((int) $doc->rowid))) {
			$this->db->rollback();
			return $this->fail();
		}
		$this->db->commit();
		if ($doc->kind !== 'customer') {
			$doc = $this->get($id);
			if ($this->writePdf($doc, $user) === '') {
				return -1;
			}
		}
		// Customers who confirmed an older version of a renewing rule: "neue Fassung nötig".
		if ($number > 1) {
			require_once __DIR__.'/werkbankdocs.class.php';
			$renew = new WerkbankDocs($this->db);
			$renew->markOutdated((string) $doc->slug, dol_print_date($date, '%Y-%m-%d'), $user);
		}
		// A successor of a renamed document is there now: rules and settings follow (WerkbankDocs::RENAMED).
		require_once __DIR__.'/werkbankdocs.class.php';
		if (in_array($doc->slug, array_column(WerkbankDocs::RENAMED, 0), true)) {
			global $conf;
			$docs = new WerkbankDocs($this->db);
			$docs->migrateRenamed((int) $conf->entity);
		}
		return $number;
	}

	/**
	 * PDF of the latest version into the Unterlagen folder (<slug>.pdf) and
	 * the archive (Archiv/<slug>-v<n>.pdf). Placeholders of the company and
	 * the prices are filled; with prices the "Stand" is today.
	 *
	 * @param object $doc     Document
	 * @param User   $user    User
	 * @param bool   $archive Also the archive copy (not when only prices changed)
	 * @return string         Path in the folder, '' on error
	 */
	public function writePdf($doc, $user, $archive = true)
	{
		if ($doc->kind === 'customer') {
			// Made per customer only; a general PDF would go out blank.
			$this->removeBlank($doc, $user);
			$this->error = 'WerkbankDocCustomerNoPdf';
			return '';
		}
		$record = $this->asRecord($doc);
		if (!$record) {
			$this->error = 'WerkbankDocNotReleased';
			return '';
		}
		$stand = (int) $record->tms;
		// Placeholders of the company, the date and the prices (a document for
		// a customer is filled when it is generated for one).
		if ($doc->kind !== 'customer' && strpos((string) $record->answer, '__') !== false) {
			require_once __DIR__.'/werkbankvars.class.php';
			require_once __DIR__.'/werkbankpricelist.class.php';
			if (WerkbankPricelist::usesPrices($record->answer)) {
				$stand = dol_now();
			}
			$record->answer = WerkbankVars::fill((string) $record->answer, WerkbankVars::values($this->db, null));
		}
		$unterlagen = new WerkbankUnterlagen($this->db);
		$path = $unterlagen->generate($record, $user, $stand);
		if ($path === '') {
			$this->error = $unterlagen->error;
			return '';
		}
		// A file name changed since the last release: the old file goes, no duplicate stays.
		$unterlagen->removeOldFiles('ittabpdf_doc', (int) $doc->rowid, basename($path));
		if (!empty($doc->fk_km)) {
			$unterlagen->removeOldFiles('knowledgemanagement_knowledgerecord', (int) $doc->fk_km, basename($path));
		}
		if (!$archive) {
			return $path;
		}
		$archive = WerkbankUnterlagen::dir().'/Archiv';
		if ($unterlagen->ensureEcmDirectory($user, WerkbankUnterlagen::relativeDir().'/Archiv') > 0) {
			$name = $doc->slug.'-v'.((int) $doc->version).'.pdf';
			dol_copy($path, $archive.'/'.$name, '0', 1);
			$this->db->query("UPDATE ".MAIN_DB_PREFIX."ittabpdf_docversion SET filename = '".$this->db->escape($name)."'"
				." WHERE fk_doc = ".((int) $doc->rowid)." AND version = ".((int) $doc->version));
		}
		return $path;
	}

	/**
	 * Take the general PDF of a template per customer out of the Unterlagen
	 * folder (written there while it was another kind, or by an older
	 * version): only files the module wrote, never uploads.
	 *
	 * @param object|null $doc  Document
	 * @param User        $user User
	 * @return int              Files removed
	 */
	public function removeBlank($doc, $user)
	{
		if (!$doc) {
			return 0;
		}
		$file = WerkbankUnterlagen::dir().'/'.$doc->slug.'.pdf';
		if (!is_file($file)) {
			return 0;
		}
		$rel = WerkbankUnterlagen::relativeDir();
		$resql = $this->db->query("SELECT rowid, gen_or_uploaded FROM ".MAIN_DB_PREFIX."ecm_files WHERE filepath = '".$this->db->escape($rel)."'"
			." AND filename = '".$this->db->escape($doc->slug.'.pdf')."'");
		$row = $resql ? $this->db->fetch_object($resql) : null;
		if ($row && $row->gen_or_uploaded !== 'generated') {
			return 0;
		}
		dol_delete_file($file, 0, 1);
		return 1;
	}

	/**
	 * After an update: no blank PDF of a template per customer stays in the folder.
	 *
	 * @param User $user User
	 * @return int       Files removed
	 */
	public function removeBlanks($user)
	{
		$removed = 0;
		foreach ($this->all(array('kind' => 'customer')) as $doc) {
			$removed += $this->removeBlank($doc, $user);
		}
		return $removed;
	}

	/**
	 * Why a document cannot be deleted: public, or it is at a customer
	 * (events of the per customer history, signatures given for it).
	 *
	 * @param object $doc Document
	 * @return string[]   Translation keys, empty = may be deleted
	 */
	public function deleteBlockers($doc)
	{
		$why = array();
		if ((int) $doc->public) {
			$why[] = 'WerkbankDocDeletePublic';
		}
		$slug = "'".$this->db->escape((string) $doc->slug)."'";
		$events = $this->rows("SELECT COUNT(*) AS found FROM ".MAIN_DB_PREFIX."ittabpdf_docevent WHERE slug = ".$slug." AND entity = ".((int) $doc->entity));
		$signatures = $this->rows("SELECT COUNT(*) AS found FROM ".MAIN_DB_PREFIX."ittabpdf_signature AS s"
			." INNER JOIN ".MAIN_DB_PREFIX."ittabpdf_docevent AS e ON e.rowid = s.fk_object WHERE s.kind = 'doc' AND e.slug = ".$slug);
		if (($events && (int) $events[0]->found > 0) || ($signatures && (int) $signatures[0]->found > 0)) {
			$why[] = 'WerkbankDocDeleteInUse';
		}
		return $why;
	}

	/**
	 * Delete a document that no customer has: the record, its versions and
	 * its rules. The archived PDFs stay in "Archiv" (retention); the current
	 * PDF the module wrote leaves the Unterlagen folder and the default
	 * attachments. The slug and the knowledge article are remembered, so
	 * importKnowledge() does not bring it back.
	 *
	 * @param int  $id   Document
	 * @param User $user User
	 * @return int       1, -1 on error (error = translation key)
	 */
	public function delete($id, $user)
	{
		global $conf;
		$doc = $this->get($id);
		if (!$doc) {
			$this->error = 'WerkbankDocUnknown';
			return -1;
		}
		$why = $this->deleteBlockers($doc);
		if ($why) {
			$this->error = $why[0];
			return -1;
		}
		$slug = "'".$this->db->escape((string) $doc->slug)."'";
		$this->db->begin();
		if (!$this->db->query("DELETE FROM ".MAIN_DB_PREFIX."ittabpdf_docrule WHERE slug = ".$slug." AND entity = ".((int) $doc->entity))
			|| !$this->db->query("DELETE FROM ".MAIN_DB_PREFIX."ittabpdf_docversion WHERE fk_doc = ".((int) $doc->rowid))
			|| !$this->db->query("DELETE FROM ".MAIN_DB_PREFIX."ittabpdf_doc WHERE rowid = ".((int) $doc->rowid)." AND entity = ".((int) $conf->entity))) {
			$this->db->rollback();
			return $this->fail();
		}
		$this->db->commit();
		$this->removeBlank($doc, $user);
		require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
		$file = $doc->slug.'.pdf';
		$resql = $this->db->query("SELECT name, value FROM ".MAIN_DB_PREFIX."const WHERE entity = ".((int) $doc->entity)
			." AND (name LIKE 'ITTABPDF\\_DOCS\\_%' OR name LIKE 'ITTABPDF\\_APPEND\\_%') AND value LIKE '%".$this->db->escape($file)."%'");
		while ($resql && ($row = $this->db->fetch_object($resql))) {
			$names = array_values(array_filter(array_map('trim', explode(',', (string) $row->value)), function ($name) use ($file) {
				return $name !== '' && $name !== $file;
			}));
			dolibarr_set_const($this->db, $row->name, implode(',', $names), 'chaine', 0, '', (int) $doc->entity);
		}
		$deleted = self::deleted();
		$deleted[(string) $doc->slug] = (int) $doc->fk_km;
		dolibarr_set_const($this->db, 'ITTABPDF_DOCS_DELETED', json_encode($deleted), 'chaine', 0, '', (int) $doc->entity);
		$conf->global->ITTABPDF_DOCS_DELETED = json_encode($deleted);
		return 1;
	}

	/**
	 * Deleted documents: slug => knowledge article (0 = none).
	 *
	 * @return array<string,int>
	 */
	public static function deleted()
	{
		$list = json_decode(getDolGlobalString('ITTABPDF_DOCS_DELETED'), true);
		return is_array($list) ? array_map('intval', $list) : array();
	}

	// ------------------------------------------------------------ from the knowledge base

	/**
	 * Take over the articles of the knowledge base categories chosen for
	 * company documents (default "Rechtstexte", "Unterlagen") that are not
	 * here yet. Released articles become version 1 with the article's last
	 * change as "Stand"; drafts stay drafts. The articles are not touched.
	 * Documents deleted here (by slug or article) are left out.
	 *
	 * @param User $user User
	 * @return int       Documents taken over, -1 on error
	 */
	public function importKnowledge($user)
	{
		if (!isModEnabled('knowledgemanagement')) {
			return 0;
		}
		$unterlagen = new WerkbankUnterlagen($this->db);
		$categories = $unterlagen->categories();
		$taken = 0;
		// Deleted here on purpose: their article does not come back.
		$deleted = self::deleted();
		foreach ($unterlagen->knowledgeArticles() as $article) {
			if (isset($deleted[$article['slug']]) || in_array((int) $article['id'], $deleted, true)) {
				continue;
			}
			if ($this->rows("SELECT rowid FROM ".MAIN_DB_PREFIX."ittabpdf_doc WHERE fk_km = ".((int) $article['id']))) {
				continue;
			}
			$legal = in_array('Rechtstexte', array_map(function ($id) use ($categories) {
				return isset($categories[$id]) ? $categories[$id] : '';
			}, $article['categories']), true);
			$slug = $article['slug'];
			// A slug already used by a document made here: keep both, the article gets a suffix.
			if ($this->bySlug($slug)) {
				$slug = WerkbankUnterlagen::slugify($slug.'-'.$article['ref']);
			}
			$id = $this->save(0, array('slug' => $slug, 'title' => $article['title'], 'kind' => $legal ? 'legal' : 'internal', 'public' => $legal ? 1 : 0,
				'text' => $article['text'], 'position' => 0, 'fk_km' => $article['id']), $user);
			if ($id < 0) {
				return -1;
			}
			if ($article['status'] === 1 && $this->release($id, 'Aus dem Wissensmanagement übernommen ('.$article['ref'].')', $user, $article['changed'] ?: null) < 0) {
				return -1;
			}
			// PDFs the module wrote for this article under another name (no file name set back then).
			// Drafts keep whatever file exists: it may still be the one in use.
			if ($article['status'] === 1) {
				$unterlagen->removeOldFiles('knowledgemanagement_knowledgerecord', (int) $article['id'], $slug.'.pdf');
			}
			$taken++;
		}
		return $taken;
	}

	// ------------------------------------------------------------ helpers

	/**
	 * @param string $sql Query
	 * @return array<int,object>
	 */
	private function rows($sql)
	{
		$list = array();
		$resql = $this->db->query($sql);
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$list[] = $obj;
		}
		return $list;
	}

	/**
	 * @return int -1 with the database error
	 */
	private function fail()
	{
		$this->error = $this->db->lasterror();
		return -1;
	}
}
