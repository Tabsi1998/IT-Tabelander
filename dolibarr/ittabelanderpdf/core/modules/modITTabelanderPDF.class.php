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

include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 * Module descriptor for IT-Tabelander PDF (Werkbank document layout).
 */
class modITTabelanderPDF extends DolibarrModules
{
	/**
	 * Document model types this module ships pdf_werkbank for (llx_document_model.type).
	 */
	const MODEL_TYPES = array('propal', 'invoice', 'order', 'shipping', 'ficheinter', 'contract', 'supplier_proposal', 'order_supplier', 'reception');

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;

		// Custom module id, not distributed publicly (> 500000, no reservation).
		// dolibarr-mahnwesen uses 756220.
		$this->numero = 756230;
		$this->rights_class = 'ittabelanderpdf';
		$this->family = 'other';
		$this->module_position = '91';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = 'ModuleITTabelanderPDFDesc';
		$this->descriptionlong = 'ModuleITTabelanderPDFDescLong';
		$this->editor_name = 'IT-Tabelander';
		$this->editor_url = 'https://it.tabelander.co.at';
		$this->version = '2.4.0';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'pdf';

		$this->module_parts = array(
			// Plans the automatic e-mails on validation and payment.
			'triggers' => 1,
			'login' => 0,
			// The __ITTAB_*__ e-mail variables.
			'substitutions' => 1,
			'menus' => 0,
			'tpl' => 0,
			'barcode' => 0,
			'models' => 1,
			'printing' => 0,
			'theme' => 0,
			// Banner "automatic e-mail planned / failed" on the cards; company
			// documents: article card, mail form, ticket message.
			'hooks' => array('propalcard', 'invoicecard', 'knowledgerecordcard', 'formmail', 'ticketcard', 'thirdpartycard', 'contractcard', 'interventioncard'),
			'moduleforexternal' => 0,
		);

		// QS on interventions and from the third party (qs.php works on a phone too).
		$this->tabs = array(
			'intervention:+ittabpdfqs:WerkbankQsTab:ittabelanderpdf@ittabelanderpdf:$user->hasRight("ittabelanderpdf", "qs", "run"):/ittabelanderpdf/qs.php?fichinter=__ID__',
			'thirdparty:+ittabpdfdocs:WerkbankDocsTab,WerkbankDocs,/ittabelanderpdf/class/werkbankdocs.class.php,openCount:ittabelanderpdf@ittabelanderpdf:$user->hasRight("societe", "lire"):/ittabelanderpdf/docs.php?socid=__ID__',
			'thirdparty:+ittabpdfqs:WerkbankQsTab:ittabelanderpdf@ittabelanderpdf:$user->hasRight("ittabelanderpdf", "qs", "run") && isModEnabled("ficheinter"):/ittabelanderpdf/qs.php?socid=__ID__',
		);

		// Start page: what is open (documents, signatures, QS). The widget
		// "Fehlende Unterlagen" of 1.x is gone (2.0.1, see init()).
		$this->boxes = array(
			0 => array('file' => 'box_ittabpdf_open.php@ittabelanderpdf', 'note' => 'Offen', 'enabledbydefaulton' => 'Home'),
		);

		$this->dirs = array();
		$this->config_page_url = array('setup.php@ittabelanderpdf');
		$this->hidden = false;
		$this->depends = array();
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array('ittabelanderpdf@ittabelanderpdf');
		$this->phpmin = array(7, 4);
		$this->need_dolibarr_version = array(21, 0);

		// Automatic sending starts switched off; the owner turns each event on.
		$this->const = array(
			0 => array('ITTABPDF_ACCEPT_TEXT', 'chaine', 'Online im Kundenbereich auf it.tabelander.co.at oder per E-Mail. Gearbeitet wird erst nach Zusage.', 'How a customer accepts a proposal (Werkbank PDF)', 0, 'current', 0),
			1 => array('ITTABPDF_TAX_NOTICE', 'chaine', 'Umsatzsteuerbefreit – Kleinunternehmer gem. § 6 Abs. 1 Z 27 UStG', 'Notice below the total when the company charges no VAT (Werkbank PDF)', 0, 'current', 0),
			2 => array('ITTABPDF_AUTOSEND_PROPAL', 'chaine', '0', 'Send a validated proposal automatically', 0, 'current', 0),
			3 => array('ITTABPDF_AUTOSEND_INVOICE', 'chaine', '0', 'Send a validated invoice automatically', 0, 'current', 0),
			4 => array('ITTABPDF_AUTOSEND_PAID', 'chaine', '0', 'Send a payment confirmation when an invoice is paid', 0, 'current', 0),
			5 => array('ITTABPDF_AUTOSEND_DELAY', 'chaine', '5', 'Minutes between the event and the automatic e-mail', 0, 'current', 0),
			6 => array('ITTABPDF_PORTAL_URL', 'chaine', 'https://it.tabelander.co.at/kundenbereich', 'Customer area of the website', 0, 'current', 0),
			// The website's customer area is not live yet: off until the owner switches it on.
			7 => array('ITTABPDF_PORTAL_ENABLED', 'yesno', '0', 'Customer area of the website is live', 0, 'current', 0),
			9 => array('ITTABPDF_MAIL_LOGO_DARK', 'chaine', 'IT-Tabelander/Bilder/Logo/IT-Tabelander Banner Hell Transparent.png', 'Logo for dark mode e-mails, path below documents/ecm', 0, 'current', 0),
			10 => array('ITTABPDF_UNTERLAGEN_DIR', 'chaine', 'IT-Tabelander/Unterlagen', 'ECM folder of the company documents (Unterlagen)', 0, 'current', 0),
			11 => array('ITTABPDF_UNTERLAGEN_AUTO', 'chaine', '1', 'Write the PDF of a company document when its article is released or changed', 0, 'current', 0),
			// Default attachments of the mail form, file names in the folder; missing files are skipped.
			12 => array('ITTABPDF_DOCS_PROPAL_SEND_B2B', 'chaine', 'agb-unternehmer.pdf,preisliste-firma.pdf', 'Company documents attached to proposal e-mails to companies', 0, 'current', 0),
			13 => array('ITTABPDF_DOCS_PROPAL_SEND_B2C', 'chaine', 'nutzungsbedingungen.pdf,widerruf.pdf,preisliste-privat.pdf', 'Company documents attached to proposal e-mails to private customers', 0, 'current', 0),
			14 => array('ITTABPDF_QS_BLOCK_CLOSE', 'chaine', '1', 'An intervention cannot be closed while a QS of it has required points open', 0, 'current', 0),
			15 => array('ITTABPDF_QS_APPEND_WORKREPORT', 'chaine', '0', 'Put the test reports behind the work report PDF', 0, 'current', 0),
			16 => array('ITTABPDF_DOCS_CONTRACT_CHECK', 'chaine', 'warn', 'Activating a contract line without its required documents: off, warn or block', 0, 'current', 0),
			17 => array('ITTABPDF_DOCS_BANNER', 'chaine', '1', 'Show missing required documents on customer, proposal, contract and intervention cards', 0, 'current', 0),
			8 => array('ITTABPDF_ACCEPT_TEXT_NOPORTAL', 'chaine', 'Bitte kurz per E-Mail an __MYCOMPANY_EMAIL__ bestätigen. Gearbeitet wird erst nach Zusage.', 'How a customer accepts a proposal without the customer area (Werkbank PDF)', 0, 'current', 0),
		);

		// Every 5 minutes: send the automatic e-mails that are due.
		$this->cronjobs = array(
			0 => array(
				'label' => 'IT-Tabelander PDF: automatic e-mails',
				'jobtype' => 'method',
				'class' => '/ittabelanderpdf/class/werkbankmailqueue.class.php',
				'objectname' => 'WerkbankMailQueue',
				'method' => 'runCron',
				'parameters' => '',
				'comment' => 'Sends the planned proposal, invoice and payment e-mails once their delay is over.',
				'frequency' => 5,
				'unitfrequency' => 60,
				'status' => 1,
				'test' => 'isModEnabled("ittabelanderpdf")',
				'priority' => 50,
			),
		);

		$this->rights = array(
			array(75623001, 'Run QS checklists and close them with a test report', 'w', 0, 'qs', 'run'),
			array(75623002, 'Manage the QS checklists (kinds of job and their points)', 'w', 0, 'qs', 'manage'),
			array(75623003, 'Read company documents and legal texts (Unterlagen)', 'r', 1, 'unterlagen', 'read'),
			array(75623004, 'Edit and release company documents and legal texts', 'w', 0, 'unterlagen', 'write'),
		);
		$this->menu = array();
		$this->menu[0] = array(
			'fk_menu' => 'fk_mainmenu=billing',
			'type' => 'left',
			'titre' => 'WerkbankAutoTitle',
			'prefix' => img_picto('', 'email', 'class="pictofixedwidth"'),
			'mainmenu' => 'billing',
			'leftmenu' => 'ittabpdf_queue',
			'url' => '/ittabelanderpdf/queue.php',
			'langs' => 'ittabelanderpdf@ittabelanderpdf',
			'position' => 1900,
			'enabled' => 'isModEnabled("ittabelanderpdf")',
			'perms' => '$user->hasRight("facture", "lire") || $user->hasRight("propal", "lire")',
			'target' => '',
			'user' => 0,
		);
		$this->menu[3] = array(
			'fk_menu' => 'fk_mainmenu=companies',
			'type' => 'left',
			'titre' => 'WerkbankDocListTitle',
			'prefix' => img_picto('', 'pdf', 'class="pictofixedwidth"'),
			'mainmenu' => 'companies',
			'leftmenu' => 'ittabpdf_unterlagen',
			'url' => '/ittabelanderpdf/unterlagen_list.php',
			'langs' => 'ittabelanderpdf@ittabelanderpdf',
			'position' => 2900,
			'enabled' => 'isModEnabled("ittabelanderpdf")',
			'perms' => '$user->hasRight("ittabelanderpdf", "unterlagen", "read")',
			'target' => '',
			'user' => 0,
		);
		$this->menu[4] = array(
			'fk_menu' => 'fk_mainmenu=companies,fk_leftmenu=ittabpdf_unterlagen',
			'type' => 'left',
			'titre' => 'WerkbankDocNew',
			'mainmenu' => 'companies',
			'leftmenu' => 'ittabpdf_unterlagen_new',
			'url' => '/ittabelanderpdf/unterlage_card.php?action=create',
			'langs' => 'ittabelanderpdf@ittabelanderpdf',
			'position' => 2901,
			'enabled' => 'isModEnabled("ittabelanderpdf")',
			'perms' => '$user->hasRight("ittabelanderpdf", "unterlagen", "write")',
			'target' => '',
			'user' => 0,
		);
		$this->menu[1] = array(
			'fk_menu' => 'fk_mainmenu=commercial,fk_leftmenu=ficheinter',
			'type' => 'left',
			'titre' => 'WerkbankQsMenu',
			'mainmenu' => 'commercial',
			'leftmenu' => 'ittabpdf_qs',
			'url' => '/ittabelanderpdf/qs.php',
			'langs' => 'ittabelanderpdf@ittabelanderpdf',
			'position' => 2210,
			'enabled' => 'isModEnabled("ittabelanderpdf") && isModEnabled("ficheinter")',
			'perms' => '$user->hasRight("ittabelanderpdf", "qs", "run")',
			'target' => '',
			'user' => 0,
		);
		$this->menu[2] = array(
			'fk_menu' => 'fk_mainmenu=commercial,fk_leftmenu=ficheinter',
			'type' => 'left',
			'titre' => 'WerkbankQsChecklists',
			'mainmenu' => 'commercial',
			'leftmenu' => 'ittabpdf_qs_setup',
			'url' => '/ittabelanderpdf/admin/werkstatt.php',
			'langs' => 'ittabelanderpdf@ittabelanderpdf',
			'position' => 2211,
			'enabled' => 'isModEnabled("ittabelanderpdf") && isModEnabled("ficheinter")',
			'perms' => '$user->hasRight("ittabelanderpdf", "qs", "manage")',
			'target' => '',
			'user' => 0,
		);
	}

	/**
	 * Activation: constants, extra fields, and the Werkbank models switched
	 * on (not made the default; that stays a choice in each setup page).
	 *
	 * @param string $options Options when enabling module ('', 'noboxes')
	 * @return int<-1,1>      1 if OK, <=0 if KO
	 */
	public function init($options = '')
	{
		include_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
		include_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($this->db);
		// Contracts for ongoing services: printed in the info block of the
		// contract PDF when filled, never with a default.
		// The third party's form of address for the automatic e-mails: 0 = Sie.
		$fields = array(
			array('ittab_mindestlaufzeit', 'WerkbankExtraMinimumTerm', 'int', 100, '10', 'contrat', ''),
			array('ittab_kuendigungsfrist', 'WerkbankExtraNoticePeriod', 'varchar', 101, '128', 'contrat', ''),
			array('ittab_du', 'WerkbankExtraDu', 'boolean', 100, '', 'societe', '0'),
		);
		// The file name of a company document; only with the knowledge base,
		// whose extra field table exists only once it is switched on (checked
		// by the table: a module switched on in the same request is not
		// visible to isModEnabled() yet).
		if ($this->db->DDLListTables($GLOBALS['conf']->db->name, MAIN_DB_PREFIX.'knowledgemanagement_knowledgerecord_extrafields')) {
			$fields[] = array('ittab_slug', 'WerkbankExtraSlug', 'varchar', 100, '64', 'knowledgemanagement_knowledgerecord', '', 'WerkbankExtraSlugHelp');
		}
		// How a product shows in the price list (#205); the table exists once products are on.
		if ($this->db->DDLListTables($GLOBALS['conf']->db->name, MAIN_DB_PREFIX.'product_extrafields')) {
			$fields[] = array('ittab_preisanzeige', 'WerkbankExtraPriceDisplay', 'select', 102, '', 'product', 'fest', 'WerkbankExtraPriceDisplayHelp',
				array('options' => array('fest' => 'fest', 'ab' => 'ab', 'angebot' => 'laut Angebot', 'nicht' => 'nicht in Preisliste')));
		}
		// Device data for the intake slip, on tickets (requests come in as tickets).
		// Yes/no as a select: "not asked yet" stays empty, unlike a boolean.
		if ($this->db->DDLListTables($GLOBALS['conf']->db->name, MAIN_DB_PREFIX.'ticket_extrafields')) {
			$yesno = array('options' => array('1' => 'Ja', '2' => 'Nein'));
			$backup = array('options' => array('1' => 'Ja', '2' => 'Nein', '3' => 'Keine wichtigen Daten'));
			$kinds = array('options' => array('pc' => 'PC', 'notebook' => 'Notebook', 'konsole' => 'Konsole', 'controller' => 'Controller',
				'tablet' => 'Tablet', 'smartphone' => 'Smartphone', 'drucker' => 'Drucker', 'sonstiges' => 'Sonstiges'));
			$ticketFields = array(
				array('ittab_geraet_art', 'WerkbankExtraDeviceKind', 'select', 110, '', $kinds),
				array('ittab_geraet_modell', 'WerkbankExtraDeviceModel', 'varchar', 111, '128', ''),
				array('ittab_geraet_sn', 'WerkbankExtraDeviceSerial', 'varchar', 112, '64', ''),
				array('ittab_zubehoer', 'WerkbankExtraAccessories', 'varchar', 113, '255', ''),
				array('ittab_zustand', 'WerkbankExtraCondition', 'text', 114, '', ''),
				array('ittab_fehler', 'WerkbankExtraFault', 'text', 115, '', ''),
				array('ittab_zugang', 'WerkbankExtraAccessNeeded', 'select', 116, '', $yesno),
				array('ittab_sicherung', 'WerkbankExtraBackupDone', 'select', 117, '', $backup),
			);
			foreach ($ticketFields as $field) {
				$result = $extrafields->addExtraField($field[0], $field[1], $field[2], $field[3], $field[4], 'ticket', 0, 0, '', $field[5], 1, '', '1', '', '', '', 'ittabelanderpdf@ittabelanderpdf', 'isModEnabled("ittabelanderpdf")');
				if ($result < 0) {
					$this->error = $extrafields->error;
					return -1;
				}
			}
		}
		foreach ($fields as $field) {
			$result = $extrafields->addExtraField($field[0], $field[1], $field[2], $field[3], $field[4], $field[5], 0, 0, $field[6], isset($field[8]) ? $field[8] : '', 1, '', '1', isset($field[7]) ? $field[7] : '', '', '', 'ittabelanderpdf@ittabelanderpdf', 'isModEnabled("ittabelanderpdf")');
			if ($result < 0) {
				$this->error = $extrafields->error;
				return -1;
			}
		}

		// Dolibarr 23: enabling Categories creates the category link tables only for
		// invoices and orders (modCategorie::init). On installs that never ran the
		// full migration, proposal/intervention/supplier-proposal cards then fail
		// with "Table llx_categorie_propal doesn't exist" (seen 24.11.2026). Load
		// Dolibarr's own table files for them; run_sql skips tables that exist.
		if (isModEnabled('categorie')) {
			foreach (array('propal' => 'propal', 'fichinter' => 'ficheinter', 'supplier_proposal' => 'supplier_proposal') as $suffix => $module) {
				if (isModEnabled($module)) {
					$this->_load_tables('/install/mysql/', $suffix);
				}
			}
		}

		if ($this->_load_tables('/ittabelanderpdf/sql/') < 0) {
			return -1;
		}
		// Company documents of earlier versions came from the knowledge base:
		// take those articles over once (they stay where they are).
		dol_include_once('/ittabelanderpdf/class/werkbankdoc.class.php');
		$store = new WerkbankDoc($this->db);
		if ($this->db->DDLListTables($GLOBALS['conf']->db->name, MAIN_DB_PREFIX.'knowledgemanagement_knowledgerecord') && !$store->all()) {
			if ($store->importKnowledge($GLOBALS['user']) < 0) {
				dol_syslog('ittabelanderpdf: takeover of knowledge articles failed: '.$store->error, LOG_WARNING);
			}
		}
		// The history in Dolibarr's agenda (2.0.0): the event type, and what happened so far, once.
		dol_include_once('/ittabelanderpdf/class/werkbankagenda.class.php');
		if (WerkbankAgenda::ensureType($this->db) > 0) {
			$agenda = new WerkbankAgenda($this->db);
			$agenda->backfill();
			// 2.0.1: titles of 2.0.0 with the date as MM/DD/YYYY.
			$agenda->fixDates();
		}
		// 2.0.1: the widget "Fehlende Unterlagen" is replaced by "Offen": off every start page.
		$old = "SELECT rowid FROM ".MAIN_DB_PREFIX."boxes_def WHERE file = 'box_ittabpdf_docs.php@ittabelanderpdf'";
		$this->db->query("DELETE FROM ".MAIN_DB_PREFIX."boxes WHERE box_id IN (SELECT rowid FROM (".$old.") AS old)");
		$this->db->query("DELETE FROM ".MAIN_DB_PREFIX."boxes_def WHERE file = 'box_ittabpdf_docs.php@ittabelanderpdf'");
		// A template per customer never lies blank in the folder (1.8.0).
		$store->removeBlanks($GLOBALS['user']);
		// The shipped rules for company documents, only when there are none yet.
		dol_include_once('/ittabelanderpdf/class/werkbankdocs.class.php');
		$docs = new WerkbankDocs($this->db);
		if ($docs->installDefaults((int) $GLOBALS['conf']->entity) < 0) {
			$this->error = $docs->error;
			return -1;
		}
		// Renamed documents (1.8.2: IT care instead of hosting): rules and settings follow.
		if ($docs->migrateRenamed((int) $GLOBALS['conf']->entity) < 0) {
			dol_syslog('ittabelanderpdf: moving rules to renamed documents failed: '.$docs->error, LOG_WARNING);
		}
		// The shipped QS checklists, only when there are none yet.
		dol_include_once('/ittabelanderpdf/class/werkbankqs.class.php');
		$qs = new WerkbankQs($this->db);
		if ($qs->installDefaults((int) $GLOBALS['conf']->entity) < 0) {
			$this->error = $qs->error;
			return -1;
		}
		dol_include_once('/ittabelanderpdf/class/werkbankmailtemplates.class.php');
		// Labels of 1.7.0 and earlier ("Angebot (Sie)") first, so nothing is installed twice.
		if (WerkbankMailTemplates::renameLabels($this->db, (int) $GLOBALS['conf']->entity) < 0) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		if (WerkbankMailTemplates::install($this->db, (int) $GLOBALS['conf']->entity) < 0) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		// Templates still holding an earlier default text get the current one;
		// edited ones stay, the setup page offers to replace them.
		$upgrade = WerkbankMailTemplates::upgrade($this->db, (int) $GLOBALS['conf']->entity);
		if ($upgrade === -1) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		// BCC of the automatic e-mails: the company address unless set.
		if (!getDolGlobalString('ITTABPDF_AUTOSEND_BCC') && !empty($GLOBALS['mysoc']->email)) {
			dolibarr_set_const($this->db, 'ITTABPDF_AUTOSEND_BCC', $GLOBALS['mysoc']->email, 'chaine', 0, '', $GLOBALS['conf']->entity);
		}

		$sql = array();
		foreach (self::MODEL_TYPES as $type) {
			$sql[] = "DELETE FROM ".MAIN_DB_PREFIX."document_model WHERE nom = 'werkbank' AND type = '".$this->db->escape($type)."' AND entity = ".((int) $GLOBALS['conf']->entity);
			$sql[] = "INSERT INTO ".MAIN_DB_PREFIX."document_model (nom, type, entity, libelle) VALUES ('werkbank', '".$this->db->escape($type)."', ".((int) $GLOBALS['conf']->entity).", 'werkbank')";
		}
		return $this->_init($sql, $options);
	}

	/**
	 * Deactivation keeps the models registered: documents already set to
	 * werkbank would otherwise fall back silently.
	 *
	 * @param string $options Options when disabling module
	 * @return int<-1,1>
	 */
	public function remove($options = '')
	{
		return $this->_remove(array(), $options);
	}
}
