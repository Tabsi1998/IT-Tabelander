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

dol_include_once('/ittabelanderpdf/class/werkbanksystemcheck.class.php');

/**
 * The setup checklist (#209, from the checklist of #92): what Dolibarr has to
 * have switched on for the website, checked here, and the steps Dolibarr
 * cannot see (website contents, tests), ticked off by hand. Reads only; the
 * ticks are the one thing it writes (ITTABPDF_SETUP_DONE).
 */
class WerkbankSetupCheck
{
	/** Modules the website needs: module name for isModEnabled(), label key. */
	const MODULES = array(
		'societe' => 'WerkbankSetupModSociete',
		'ticket' => 'WerkbankSetupModTicket',
		'agenda' => 'WerkbankSetupModAgenda',
		'propal' => 'WerkbankSetupModPropal',
		'invoice' => 'WerkbankSetupModInvoice',
		'knowledgemanagement' => 'WerkbankSetupModKnowledge',
		'category' => 'WerkbankSetupModCategory',
		'api' => 'WerkbankSetupModApi',
		'ecm' => 'WerkbankSetupModEcm',
	);

	/** Extra fields: element, code, label key. */
	const EXTRAFIELDS = array(
		array('ticket', 'abholbereit', 'WerkbankSetupFieldPickup'),
		array('societe', 'kundenbereich_gesperrt', 'WerkbankSetupFieldBlocked'),
	);

	/** Constants that name the website user, so it needs no admin rights. */
	const API_LOGINS = array('API_LOGINS_ALLOWED_FOR_GET_COMPANY', 'API_LOGINS_ALLOWED_FOR_CONST_READ');

	/** Steps ticked off by hand: group => keys (labels WerkbankSetupManual<Key>). */
	const MANUAL = array(
		'website' => array('About', 'Services', 'Gallery', 'Reviews', 'FaqCategory'),
		'tests' => array('Portal', 'Label', 'Inquiry'),
		'later' => array('Lockdown'),
	);

	/** Where the ticks are kept: JSON key => array(at, by). */
	const DONE_CONST = 'ITTABPDF_SETUP_DONE';

	/** @var DoliDB */
	private $db;

	/**
	 * @param DoliDB $db Database
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * The checks Dolibarr can answer itself.
	 *
	 * @return array<int,array{key:string,state:string,title:string,detail:string,link:string}>
	 */
	public function automatic()
	{
		$system = new WerkbankSystemCheck($this->db);
		$items = array($this->modules());
		foreach ($system->apiUser() as $item) {
			$items[] = $item;
		}
		$items[] = $this->apiLogins($system);
		$items = array_merge($items, $this->extrafields());
		$items[] = $this->ticket();
		$items[] = $this->faq();
		foreach ($system->legal() as $item) {
			$items[] = $item;
		}
		$items[] = $this->terms();
		$items[] = $this->portal();
		$items[] = $system->cron();
		return $items;
	}

	/**
	 * The steps ticked off by hand, with their tick.
	 *
	 * @return array<string,array<int,array{key:string,title:string,help:string,done:?array}>>
	 */
	public function manual()
	{
		global $langs;
		$done = $this->done();
		$groups = array();
		foreach (self::MANUAL as $group => $keys) {
			foreach ($keys as $key) {
				$groups[$group][] = array('key' => $key, 'title' => $langs->trans('WerkbankSetupManual'.$key),
					'help' => $langs->trans('WerkbankSetupManual'.$key.'Help'), 'done' => isset($done[$key]) ? $done[$key] : null);
			}
		}
		return $groups;
	}

	/**
	 * Ticks saved so far, only known keys.
	 *
	 * @return array<string,array{at:int,by:string}>
	 */
	public function done()
	{
		$saved = json_decode(getDolGlobalString(self::DONE_CONST), true);
		$done = array();
		foreach (self::MANUAL as $keys) {
			foreach ($keys as $key) {
				if (is_array($saved) && isset($saved[$key]['at'])) {
					$done[$key] = array('at' => (int) $saved[$key]['at'], 'by' => (string) ($saved[$key]['by'] ?? ''));
				}
			}
		}
		return $done;
	}

	/**
	 * Tick or untick a step.
	 *
	 * @param string $key  Key of a manual step
	 * @param bool   $on   Ticked
	 * @param User   $user Who ticks
	 * @return bool False for an unknown key or when saving failed
	 */
	public function mark($key, $on, $user)
	{
		global $conf;
		$known = false;
		foreach (self::MANUAL as $keys) {
			$known = $known || in_array($key, $keys, true);
		}
		if (!$known) {
			return false;
		}
		$done = $this->done();
		if ($on) {
			$done[$key] = array('at' => dol_now(), 'by' => (string) $user->login);
		} else {
			unset($done[$key]);
		}
		return dolibarr_set_const($this->db, self::DONE_CONST, json_encode($done), 'chaine', 0, '', $conf->entity) > 0;
	}

	/**
	 * @param string $key    Key
	 * @param string $state  ok, warn, error
	 * @param string $title  Title
	 * @param string $detail What it means / what to do
	 * @param string $link   Where to fix it
	 * @return array<string,string>
	 */
	private function item($key, $state, $title, $detail, $link = '')
	{
		return array('key' => $key, 'state' => $state, 'title' => $title, 'detail' => $detail, 'link' => $link);
	}

	/**
	 * @return array<string,string>
	 */
	private function modules()
	{
		global $langs;
		$missing = array();
		foreach (self::MODULES as $module => $label) {
			if (!isModEnabled($module)) {
				$missing[] = $langs->transnoentitiesnoconv($label);
			}
		}
		return $this->item('modules', $missing ? 'error' : 'ok', $langs->trans('WerkbankSetupModules'),
			$missing ? $langs->trans('WerkbankSetupModulesMissing', dol_escape_htmltag(implode(', ', $missing))) : $langs->trans('WerkbankSetupModulesOk'),
			DOL_URL_ROOT.'/admin/modules.php');
	}

	/**
	 * @param WerkbankSystemCheck $system System check (finds the website user)
	 * @return array<string,string>
	 */
	private function apiLogins($system)
	{
		global $langs;
		$link = DOL_URL_ROOT.'/admin/const.php';
		$id = $system->websiteUser();
		$login = '';
		if ($id > 0) {
			$api = new User($this->db);
			if ($api->fetch($id) > 0) {
				$login = (string) $api->login;
			}
		}
		$missing = array();
		foreach (self::API_LOGINS as $const) {
			$logins = array_map('trim', explode(',', getDolGlobalString($const)));
			if ($login === '' ? !array_filter($logins) : !in_array($login, $logins, true)) {
				$missing[] = $const;
			}
		}
		if ($missing) {
			$detail = $login === '' ? $langs->trans('WerkbankSetupApiLoginsMissing', implode(', ', $missing))
				: $langs->trans('WerkbankSetupApiLoginsMissingUser', dol_escape_htmltag($login), implode(', ', $missing));
			return $this->item('apilogins', 'warn', $langs->trans('WerkbankSetupApiLogins'), $detail, $link);
		}
		return $this->item('apilogins', 'ok', $langs->trans('WerkbankSetupApiLogins'), $langs->trans('WerkbankSetupApiLoginsOk', implode(', ', self::API_LOGINS)), $link);
	}

	/**
	 * @return array<int,array<string,string>>
	 */
	private function extrafields()
	{
		global $langs, $conf;
		$items = array();
		$links = array('ticket' => DOL_URL_ROOT.'/admin/ticket_extrafields.php', 'societe' => DOL_URL_ROOT.'/societe/admin/societe_extrafields.php');
		foreach (self::EXTRAFIELDS as $field) {
			list($element, $code, $label) = $field;
			$resql = $this->db->query("SELECT type FROM ".MAIN_DB_PREFIX."extrafields WHERE elementtype = '".$this->db->escape($element)."'"
				." AND name = '".$this->db->escape($code)."' AND entity IN (0, ".((int) $conf->entity).")");
			$row = $resql ? $this->db->fetch_object($resql) : null;
			$title = $langs->trans('WerkbankSetupField', $langs->transnoentitiesnoconv($label));
			if (!$row) {
				$items[] = $this->item('field-'.$code, 'error', $title, $langs->trans('WerkbankSetupFieldMissing', $code), $links[$element]);
			} elseif ((string) $row->type !== 'boolean') {
				$items[] = $this->item('field-'.$code, 'warn', $title, $langs->trans('WerkbankSetupFieldType', $code, dol_escape_htmltag((string) $row->type)), $links[$element]);
			} else {
				$items[] = $this->item('field-'.$code, 'ok', $title, $langs->trans('WerkbankSetupFieldOk', $code), $links[$element]);
			}
		}
		return $items;
	}

	/**
	 * Ticket module: notification to the workshop, sender, public interface
	 * on with the website's status page as its address.
	 *
	 * @return array<string,string>
	 */
	private function ticket()
	{
		global $langs;
		$link = DOL_URL_ROOT.'/admin/ticket.php';
		if (!isModEnabled('ticket')) {
			return $this->item('ticket', 'error', $langs->trans('WerkbankSetupTicket'), $langs->trans('WerkbankSetupTicketOff'), DOL_URL_ROOT.'/admin/modules.php');
		}
		$missing = array();
		if (trim(getDolGlobalString('TICKET_NOTIFICATION_EMAIL_TO')) === '') {
			$missing[] = $langs->transnoentitiesnoconv('WerkbankSetupTicketTo');
		}
		if (trim(getDolGlobalString('TICKET_NOTIFICATION_EMAIL_FROM')) === '') {
			$missing[] = $langs->transnoentitiesnoconv('WerkbankSetupTicketFrom');
		}
		if (!getDolGlobalInt('TICKET_ENABLE_PUBLIC_INTERFACE')) {
			$missing[] = $langs->transnoentitiesnoconv('WerkbankSetupTicketPublic');
		}
		$url = trim(getDolGlobalString('TICKET_URL_PUBLIC_INTERFACE'));
		if (!preg_match('~^https://[^/]+/status/?$~', $url)) {
			$missing[] = $langs->transnoentitiesnoconv('WerkbankSetupTicketUrl');
		}
		if ($missing) {
			return $this->item('ticket', 'warn', $langs->trans('WerkbankSetupTicket'), $langs->trans('WerkbankSetupTicketMissing', dol_escape_htmltag(implode(', ', $missing))), $link);
		}
		return $this->item('ticket', 'ok', $langs->trans('WerkbankSetupTicket'), $langs->trans('WerkbankSetupTicketOk', dol_escape_htmltag($url)), $link);
	}

	/**
	 * FAQ: a category of the knowledge base (not "Rechtstexte" or
	 * "Unterlagen") with released articles. Which one the website shows is
	 * chosen on the website; here only whether there is something to show.
	 *
	 * @return array<string,string>
	 */
	private function faq()
	{
		global $langs;
		$link = DOL_URL_ROOT.'/knowledgemanagement/knowledgerecord_list.php';
		if (!isModEnabled('knowledgemanagement') || !isModEnabled('category')) {
			return $this->item('faq', 'error', $langs->trans('WerkbankSetupFaq'), $langs->trans('WerkbankSetupFaqOff'), DOL_URL_ROOT.'/admin/modules.php');
		}
		$resql = $this->db->query("SELECT c.label, SUM(CASE WHEN k.status = 1 THEN 1 ELSE 0 END) AS released, SUM(CASE WHEN k.status = 0 THEN 1 ELSE 0 END) AS drafts"
			." FROM ".MAIN_DB_PREFIX."categorie AS c"
			." LEFT JOIN ".MAIN_DB_PREFIX."categorie_knowledgemanagement AS ck ON ck.fk_categorie = c.rowid"
			." LEFT JOIN ".MAIN_DB_PREFIX."knowledgemanagement_knowledgerecord AS k ON k.rowid = ck.fk_knowledgemanagement"
			." WHERE c.type = 13 AND c.entity IN (".getEntity('category').") AND c.label NOT IN ('Rechtstexte', 'Unterlagen')"
			." GROUP BY c.rowid, c.label ORDER BY c.label");
		$parts = array();
		$released = 0;
		while ($resql && ($row = $this->db->fetch_object($resql))) {
			$released += (int) $row->released;
			$parts[] = $langs->transnoentitiesnoconv('WerkbankSetupFaqCount', (string) $row->label, (int) $row->released, (int) $row->drafts);
		}
		if (!$parts) {
			return $this->item('faq', 'warn', $langs->trans('WerkbankSetupFaq'), $langs->trans('WerkbankSetupFaqNoCategory'), DOL_URL_ROOT.'/categories/index.php?type=knowledgemanagement');
		}
		$detail = dol_escape_htmltag(implode('; ', $parts));
		return $this->item('faq', $released ? 'ok' : 'warn', $langs->trans('WerkbankSetupFaq'),
			$langs->trans($released ? 'WerkbankSetupFaqOk' : 'WerkbankSetupFaqNone', $detail), $link);
	}

	/**
	 * The terms of use as PDF behind every proposal: the module's own choice
	 * (setup → documents) or Dolibarr's (Setup → PDF), the same rule as
	 * WerkbankUnterlagen::appendFor().
	 *
	 * @return array<string,string>
	 */
	private function terms()
	{
		global $langs;
		require_once __DIR__.'/werkbankunterlagen.class.php';
		$files = (new WerkbankUnterlagen($this->db))->appendFor((object) array('element' => 'propal'));
		if ($files) {
			return $this->item('terms', 'ok', $langs->trans('WerkbankSetupTerms'),
				$langs->trans('WerkbankSetupTermsOk', dol_escape_htmltag(implode(', ', array_map('basename', $files)))), DOL_URL_ROOT.'/admin/pdf_other.php');
		}
		return $this->item('terms', 'warn', $langs->trans('WerkbankSetupTerms'), $langs->trans('WerkbankSetupTermsNone'), DOL_URL_ROOT.'/admin/pdf_other.php');
	}

	/**
	 * @return array<string,string>
	 */
	private function portal()
	{
		global $langs;
		$on = getDolGlobalInt('ITTABPDF_PORTAL_ENABLED');
		return $this->item('portal', $on ? 'ok' : 'warn', $langs->trans('WerkbankSetupPortal'),
			$langs->trans($on ? 'WerkbankSetupPortalOk' : 'WerkbankSetupPortalOff'), dol_buildpath('/ittabelanderpdf/admin/setup.php', 1));
	}
}
