<?php
/* Copyright (C) 2026 MyStore
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    custom/mystore/class/actions_mystore.class.php
 * \ingroup mystore
 * \brief   Hooks for MyStore module: partial refund (credit note) from the TakePOS screen.
 *
 * Registered on context 'takeposinvoice' (see modMyStore module_parts).
 * - completeTakePosInvoiceHeader: injects a "Refund" button next to the core
 *   "Create credit note" button and a modal to pick lines/quantities to return.
 * - doActions: handles action=refundlines (AJAX): creates a partial credit note,
 *   restocks returned products into the terminal warehouse and registers the
 *   cash refund payment. Answers JSON and exits.
 */

require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

/**
 * Class ActionsMystore
 */
class ActionsMystore
{
	/**
	 * @var DoliDB Database handler.
	 */
	public $db;

	/**
	 * @var string Error code (or message)
	 */
	public $error = '';

	/**
	 * @var string[] Errors
	 */
	public $errors = array();

	/**
	 * @var string[] Warnings
	 */
	public $warnings = array();

	/**
	 * @var array Hook results. Propagated to $hookmanager->resArray for later reuse
	 */
	public $results = array();

	/**
	 * @var ?string String displayed by executeHook() immediately after return
	 */
	public $resprints;

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Is the given user a member of the "sales" landing group?
	 *
	 * The group name defaults to "Sales" and can be overridden with the global
	 * constant MYSTORE_POS_LANDING_GROUP. Membership is scoped to the current
	 * entity. Shared by the login redirect and the header CSS hiding below.
	 *
	 * @param User $user User to test
	 * @return bool			True if the user belongs to the target group
	 */
	private function userInSalesGroup($user)
	{
		if (empty($user) || empty($user->id)) {
			return false;
		}

		$targetgroup = getDolGlobalString('MYSTORE_POS_LANDING_GROUP', 'Sales');
		if (empty($targetgroup)) {
			return false;
		}

		$ismember = false;
		$sql = "SELECT ug.rowid";
		$sql .= " FROM ".MAIN_DB_PREFIX."usergroup as ug";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."usergroup_user as ugu ON ugu.fk_usergroup = ug.rowid";
		$sql .= " WHERE ugu.fk_user = ".((int) $user->id);
		$sql .= " AND ug.entity IN (".getEntity('usergroup').")";
		$sql .= " AND ug.nom = '".$this->db->escape($targetgroup)."'";
		$resql = $this->db->query($sql);
		if ($resql) {
			$ismember = ($this->db->num_rows($resql) > 0);
			$this->db->free($resql);
		}

		return $ismember;
	}

	/**
	 * printCommonFooter hook (context 'main', fired on every back-office page).
	 *
	 * For members of the "sales" group, injects a small CSS block that hides three
	 * top-header items on the right side: the Home tab, the global search input and
	 * its clear/submit affordance. Everyone else is left untouched.
	 *
	 * printCommonFooter does not emit $hookmanager->resPrint, so the HTML must be
	 * printed directly here (returning 0 keeps the normal footer running).
	 *
	 * @param array<string,mixed>	$parameters		Hook metadata (context, etc...)
	 * @param CommonObject|string	$object			Current object (unused)
	 * @param string				$action			Current action
	 * @param HookManager			$hookmanager	Hook manager
	 * @return int									0 = OK
	 */
	public function printCommonFooter($parameters, &$object, &$action, $hookmanager)
	{
		global $user;

		if (!$this->userInSalesGroup($user)) {
			return 0;
		}

		print "\n<!-- mystore: hide header items for the Sales group -->\n";
		print '<style type="text/css">'."\n";
		// Home tab in the top horizontal menu.
		print "#mainmenutd_home { display: none !important; }\n";
		// Whole top-right global search dropdown (input + magnifier + clear button).
		print "#topmenu-global-search-dropdown { display: none !important; }\n";
		// Fallbacks in case the search input is rendered outside that container.
		print "#top-global-search-input { display: none !important; }\n";
		print "#top-global-search-input::-webkit-search-cancel-button { -webkit-appearance: none; display: none !important; }\n";
		print "</style>\n";

		return 0;
	}

	/**
	 * afterLogin hook (context 'login', fired once from main.inc.php right after a
	 * successful authentication, before the MAIN_LANDING_PAGE redirect block).
	 *
	 * Sends members of the "sales" group straight to the POS terminal so that a
	 * salesperson lands on /takepos/index.php on login instead of the dashboard.
	 * Administrators and every other group are left untouched.
	 *
	 * The target group name defaults to "Sales" and can be overridden with the
	 * global constant MYSTORE_POS_LANDING_GROUP (Setup > Other Setup, or via
	 * Home > Setup > Other). The redirect only happens if the user actually holds
	 * the takepos->run permission, so a mis-configured group can never lock a user
	 * onto a page they are not allowed to open.
	 *
	 * @param array<string,mixed>	$parameters		Hook metadata (currentcontext, dol_authmode, dol_loginfo...)
	 * @param User					$object			The freshly logged-in user
	 * @param string				$action			Current action
	 * @param HookManager			$hookmanager	Hook manager
	 * @return int									0 = continue (this method exits on redirect)
	 */
	public function afterLogin($parameters, &$object, &$action, $hookmanager)
	{
		global $conf;

		// Only act in the login context.
		if (empty($parameters['currentcontext']) || $parameters['currentcontext'] != 'login') {
			return 0;
		}

		$user = $object;

		// Never redirect administrators.
		if (empty($user) || !empty($user->admin)) {
			return 0;
		}

		// Only redirect users who are actually allowed to use the POS terminal.
		if (!$user->hasRight('takepos', 'run')) {
			return 0;
		}

		// Only members of the "sales" group are sent to the POS terminal.
		if (!$this->userInSalesGroup($user)) {
			return 0;
		}

		// Send the salesperson straight to the POS terminal.
		$newurl = dol_buildpath('/takepos/index.php', 1);
		if ($_SERVER["PHP_SELF"] != $newurl) {   // avoid a redirect loop
			header('Location: '.$newurl);
			exit;
		}

		return 0;
	}

	/**
	 * Answer current AJAX request with JSON and stop.
	 *
	 * @param array<string,mixed> $data Data to encode
	 * @return never
	 */
	private function answerJson($data)
	{
		if (function_exists('top_httphead')) {
			top_httphead('application/json');
		} elseif (!headers_sent()) {
			header('Content-Type: application/json');
		}
		print json_encode($data);
		exit;
	}

	/**
	 * Handle action=refundlines called by the Refund modal (AJAX POST).
	 * Creates a credit note containing only the selected lines/quantities of the
	 * source invoice, validates it with stock increase into the terminal warehouse
	 * (same mechanism as core takepos action=creditnote) and registers the cash
	 * refund payment (same mechanism as core takepos action=valid).
	 *
	 * @param array<string,mixed>	$parameters		Hook metadata (context, etc...)
	 * @param Facture				$object			The source invoice (loaded by takepos/invoice.php from invoiceid param)
	 * @param string				$action			Current action
	 * @param HookManager			$hookmanager	Hook manager
	 * @return int									0 = OK (this method exits when it handles the action)
	 */
	public function doActions($parameters, &$object, &$action, $hookmanager)
	{
		global $conf, $langs, $user;

		// This module registers hooks under several contexts (takeposinvoice, login, main).
		// HookManager runs a module's hook method only ONCE, for the first context it finds
		// (see $modulealreadyexecuted in hookmanager.class.php), so $parameters['currentcontext']
		// may be 'main' here rather than 'takeposinvoice'. Qualify on the page's full context
		// list instead - it contains 'takeposinvoice' only on the POS invoice page.
		if (!in_array('takeposinvoice', (array) $hookmanager->contextarray)) {
			return 0;
		}
		if ($action != 'refundlines') {
			return 0;
		}

		$langs->load('mystore@mystore');

		if (!$user->hasRight('takepos', 'run') || !$user->hasRight('facture', 'creer')) {
			$this->answerJson(array('ok' => 0, 'error' => $langs->trans('NotEnoughPermissions')));
		}

		// Source invoice must be a validated (or paid) standard invoice
		if ($object->id <= 0 || $object->type == Facture::TYPE_CREDIT_NOTE || $object->status < Facture::STATUS_VALIDATED) {
			$this->answerJson(array('ok' => 0, 'error' => $langs->trans('MyStoreRefundErrorSourceInvoice')));
		}

		$lineids = GETPOST('refundlineid', 'array:int');
		$lineqtys = GETPOST('refundqty', 'array:int');

		// Build map "source line rowid" => "qty to refund", clamped to original line qty
		$sourcelines = array();
		foreach ($object->lines as $line) {
			$sourcelines[$line->id] = $line;
		}
		$torefund = array();
		if (is_array($lineids) && is_array($lineqtys)) {
			foreach ($lineids as $i => $lineid) {
				$lineid = (int) $lineid;
				$qty = isset($lineqtys[$i]) ? (float) $lineqtys[$i] : 0;
				if ($lineid > 0 && $qty > 0 && array_key_exists($lineid, $sourcelines)) {
					$torefund[$lineid] = min($qty, (float) $sourcelines[$lineid]->qty);
				}
			}
		}
		if (empty($torefund)) {
			$this->answerJson(array('ok' => 0, 'error' => $langs->trans('MyStoreRefundErrorNoLines')));
		}

		$term = isset($_SESSION['takeposterminal']) ? $_SESSION['takeposterminal'] : '';

		$error = 0;
		$errormessage = '';
		$this->db->begin();

		// Create the credit note with same source properties as core takepos action=creditnote
		$creditnote = new Facture($this->db);
		$creditnote->socid = $object->socid;
		$creditnote->date = dol_now();
		$creditnote->module_source = 'takepos';	// So the credit note appears in POS history and cash desk closing
		$creditnote->pos_source = $term;
		$creditnote->type = Facture::TYPE_CREDIT_NOTE;
		$creditnote->fk_facture_source = $object->id;
		$result = $creditnote->create($user);
		if ($result <= 0) {
			$this->db->rollback();
			$this->answerJson(array('ok' => 0, 'error' => ($creditnote->error ? $creditnote->error : 'Error creating credit note')));
		}

		// Add only the selected lines with the selected quantities.
		// Facture::addline() inverts signs itself for credit notes (qty kept positive,
		// unit price made negative) and computes correct totals for the partial qty.
		foreach ($torefund as $lineid => $qty) {
			$line = $sourcelines[$lineid];

			$vatrate = (string) $line->tva_tx;
			if (!empty($line->vat_src_code) && !preg_match('/\(/', $vatrate)) {
				$vatrate .= ' ('.$line->vat_src_code.')';
			}

			$result = $creditnote->addline(
				$line->desc,
				$line->subprice,
				$qty,
				$vatrate,
				$line->localtax1_tx,
				$line->localtax2_tx,
				$line->fk_product,
				$line->remise_percent,
				'', // date_start
				'', // date_end
				0, // fk_code_ventilation
				$line->info_bits,
				0, // fk_remise_except
				'HT',
				0, // pu_ttc
				$line->product_type,
				-1, // rang
				$line->special_code,
				'', // origin
				0, // origin_id
				0, // fk_parent_line
				$line->fk_fournprice,
				$line->pa_ht,
				'', // label
				is_array($line->array_options) ? $line->array_options : array(),
				100, // situation_percent
				0, // fk_prev_id
				$line->fk_unit
			);
			if ($result <= 0) {
				$error++;
				$errormessage = $creditnote->error;
				break;
			}
		}

		if ($error) {
			$this->db->rollback();
			$this->answerJson(array('ok' => 0, 'error' => ($errormessage ? $errormessage : 'Error adding refund lines')));
		}

		// Reload a clean object (totals, lines) before validation
		$creditnote->fetch($creditnote->id);

		// Validate the credit note. Same stock logic as core takepos action=creditnote:
		// forcing STOCK_CALCULATE_ON_BILL makes validate() record a stock reception
		// (increase) into the terminal warehouse for each product line.
		$constantforkey = 'CASHDESK_NO_DECREASE_STOCK'.$term;
		$allowstockchange = getDolGlobalString($constantforkey) != "1";

		if (isModEnabled('stock') && !isModEnabled('productbatch') && $allowstockchange) {
			$savconst = getDolGlobalString('STOCK_CALCULATE_ON_BILL');
			$conf->global->STOCK_CALCULATE_ON_BILL = 1;

			$constantforkey = 'CASHDESK_ID_WAREHOUSE'.$term;
			dol_syslog("MyStore refund: validate credit note with stock change into warehouse defined into constant ".$constantforkey." = ".getDolGlobalString($constantforkey));

			$res = $creditnote->validate($user, '', getDolGlobalInt($constantforkey), 0, 0);

			$conf->global->STOCK_CALCULATE_ON_BILL = $savconst;
		} else {
			$res = $creditnote->validate($user);
		}
		if ($res < 0) {
			$this->db->rollback();
			$this->answerJson(array('ok' => 0, 'error' => ($creditnote->error ? $creditnote->error : 'Error validating credit note')));
		}

		// Batch/lot products: record the stock receptions manually (same as core takepos action=creditnote)
		if (isModEnabled('stock') && isModEnabled('productbatch') && $allowstockchange) {
			require_once DOL_DOCUMENT_ROOT.'/product/stock/class/mouvementstock.class.php';
			$constantforkey = 'CASHDESK_ID_WAREHOUSE'.$term;
			$inventorycode = dol_print_date(dol_now(), 'dayhourlog');
			$labeltakeposmovement = 'TakePOS - '.$langs->trans("CreditNote").' '.$creditnote->ref;

			foreach ($creditnote->lines as $line) {
				if ($line->fk_product <= 0) {
					continue;
				}
				// Use the warehouse id defined on invoice line else in the setup
				$warehouseid = ($line->fk_warehouse ? $line->fk_warehouse : getDolGlobalInt($constantforkey));
				if ($warehouseid <= 0) {
					continue;
				}
				$mouvP = new MouvementStock($this->db);
				$mouvP->setOrigin($creditnote->element, $creditnote->id);
				$res2 = $mouvP->reception($user, $line->fk_product, $warehouseid, $line->qty, $line->price, $labeltakeposmovement, '', '', (string) $line->batch, '', 0, $inventorycode);
				if ($res2 < 0) {
					$error++;
					$errormessage = $mouvP->error;
					break;
				}
			}
			if ($error) {
				$this->db->rollback();
				$this->answerJson(array('ok' => 0, 'error' => ($errormessage ? $errormessage : 'Error recording stock movement')));
			}
		}

		// Register the cash refund (negative payment), same mechanism as core takepos action=valid
		require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';

		$paid = 0;
		$amountrefunded = 0;
		$bankaccount = getDolGlobalInt('CASHDESK_ID_BANKACCOUNT_CASH'.$term);
		$remaintopay = $creditnote->getRemainToPay(); // Negative for a credit note

		if ($remaintopay < 0 && (!isModEnabled('bank') || $bankaccount > 0)) {
			// Retrieve id of payment mode 'LIQ' (cash)
			$paiementid = 0;
			$sql = "SELECT id FROM ".MAIN_DB_PREFIX."c_paiement";
			$sql .= " WHERE entity IN (".getEntity('c_paiement').")";
			$sql .= " AND code = 'LIQ'";
			$resql = $this->db->query($sql);
			if ($resql) {
				$objp = $this->db->fetch_object($resql);
				if ($objp) {
					$paiementid = $objp->id;
				}
			}

			$payment = new Paiement($this->db);
			$payment->datepaye = dol_now();
			$payment->fk_account = $bankaccount;
			$payment->amounts[$creditnote->id] = $remaintopay;
			$payment->paiementid = $paiementid;
			$payment->paiementcode = 'LIQ';
			$payment->num_payment = '';

			$res = $payment->create($user);
			if ($res < 0) {
				$error++;
				$errormessage = $payment->error;
			} elseif (isModEnabled('bank')) {
				$res = $payment->addPaymentToBank($user, 'payment', '(CustomerInvoicePayment)', $bankaccount, '', '');
				if ($res < 0) {
					$error++;
					$errormessage = $payment->error;
				}
			}

			if (!$error) {
				$amountrefunded = abs($remaintopay);
				$remaintopay = $creditnote->getRemainToPay();
				if (empty(price2num($remaintopay, 'MT'))) {
					$creditnote->setPaid($user);
					$creditnote->setPaymentMethods($paiementid);
					$paid = 1;
				}
			}
		}

		if ($error) {
			$this->db->rollback();
			$this->answerJson(array('ok' => 0, 'error' => ($errormessage ? $errormessage : 'Error recording refund payment')));
		}

		$this->db->commit();

		if ($paid) {
			// Currency code (not symbol): the message is shown in a js alert() where HTML entities would not render
			$message = $langs->trans('MyStoreRefundDone', $creditnote->ref, price($amountrefunded).' '.$conf->currency);
		} else {
			$message = $langs->trans('MyStoreRefundDoneNoPayment', $creditnote->ref);
		}

		$this->answerJson(array(
			'ok' => 1,
			'creditnoteid' => $creditnote->id,
			'ref' => $creditnote->ref,
			'paid' => $paid,
			'message' => $message
		));
	}

	/**
	 * Inject the "Refund" button (next to the core "Create credit note" button)
	 * and the refund modal for the invoice currently displayed on the POS screen.
	 * Only a <script> tag is emitted: the hook output lands inside a <tr> of the
	 * POS lines table, where raw HTML would be moved around by the browser.
	 *
	 * @param array<string,mixed>	$parameters		Hook metadata (context, etc...)
	 * @param Facture				$object			The invoice currently displayed
	 * @param string				$action			Current action
	 * @param HookManager			$hookmanager	Hook manager
	 * @return int									0 = OK
	 */
	public function completeTakePosInvoiceHeader($parameters, &$object, &$action, $hookmanager)
	{
		global $conf, $langs, $user;

		$this->resprints = '';

		// This module registers hooks under several contexts (takeposinvoice, login, main).
		// HookManager runs a module's hook method only ONCE, for the first context it finds
		// (see $modulealreadyexecuted in hookmanager.class.php), so $parameters['currentcontext']
		// may be 'main' here rather than 'takeposinvoice'. Qualify on the page's full context
		// list instead - it contains 'takeposinvoice' only on the POS invoice page.
		if (!in_array('takeposinvoice', (array) $hookmanager->contextarray)) {
			return 0;
		}

		// After a completed sale (action=valid), core takepos runs parent.ClearSearch(true)
		// (takepos/invoice.php), which triggers Search2 with an empty term; that empty-term
		// branch blanks every product tile (#prodiv*) and returns WITHOUT reloading the
		// catalog, so the product grid stays empty until a full page reload. Re-render the
		// catalog for the current terminal/warehouse so the products reappear automatically.
		// This script prints at invoice.php:~1876, i.e. AFTER the ClearSearch call, so it wins.
		// Kept above the credit-note gates below so it runs even when the refund button is off.
		$repaintscript = '';
		if ($action == 'valid') {
			$repaintscript = '<script>
(function () {
	try {
		if (typeof parent.PrintCategories === "function") { parent.PrintCategories(0); }
		if (typeof parent.LoadProducts === "function") { parent.LoadProducts(0); }
	} catch (e) { if (window.console) { console.error("mystore: catalog repaint failed", e); } }
})();
</script>'."\n";
		}
		$this->resprints = $repaintscript;

		// Same visibility conditions as the core "Create credit note" button (takepos/invoice.php)
		if (!(($action == "valid" || $action == "history" || ($action == "addline" && $object->status == Facture::STATUS_CLOSED))
			&& $object->type != Facture::TYPE_CREDIT_NOTE
			&& !getDolGlobalString('TAKEPOS_NO_CREDITNOTE'))) {
			return 0;
		}
		// Show the Refund button to every POS role (same visibility as the core
		// "Create credit note" button, which is not gated by facture rights either).
		// Actually performing the refund still requires facture->creer — that check
		// lives in the doActions() refundlines handler, not here.
		if (empty($object->id) || $object->id <= 0 || empty($object->lines)) {
			return 0;
		}

		$langs->load('mystore@mystore');

		// Build one row per refundable invoice line
		$rowshtml = '';
		foreach ($object->lines as $line) {
			if ($line->qty <= 0) {
				continue;
			}
			$label = '';
			if (!empty($line->product_label)) {
				$label = $line->product_label;
			} elseif (!empty($line->desc)) {
				$label = $line->desc;
			} elseif (!empty($line->product_ref)) {
				$label = $line->product_ref;
			}
			$unitttc = ($line->qty != 0) ? price2num($line->total_ttc / $line->qty, 'MT') : 0;

			$rowshtml .= '<tr style="border-bottom:1px solid #ddd;">';
			$rowshtml .= '<td class="left" style="padding:6px 4px;">'.dol_escape_htmltag($label).'</td>';
			$rowshtml .= '<td class="right" style="padding:6px 4px;">'.price($unitttc, 0, $langs, 1, -1, -1, $conf->currency).'</td>';
			$rowshtml .= '<td class="center" style="padding:6px 4px;">'.price2num($line->qty).'</td>';
			$rowshtml .= '<td class="center nowrap" style="padding:6px 4px;">';
			$rowshtml .= '<button type="button" class="mystore-refund-step" data-dir="-1" style="width:38px;height:38px;font-size:18px;">-</button> ';
			$rowshtml .= '<input type="number" class="mystore-refund-qty" data-lineid="'.((int) $line->id).'" data-puttc="'.$unitttc.'" value="0" min="0" max="'.price2num($line->qty).'" step="1" style="width:52px;height:34px;text-align:center;font-size:16px;"> ';
			$rowshtml .= '<button type="button" class="mystore-refund-step" data-dir="1" style="width:38px;height:38px;font-size:18px;">+</button>';
			$rowshtml .= '</td>';
			$rowshtml .= '</tr>';
		}
		if (empty($rowshtml)) {
			return 0;
		}

		$modalhtml = '<div id="ModalRefund" class="modal">';
		$modalhtml .= '<div class="modal-content" style="width:90%;max-width:700px;">';
		$modalhtml .= '<div class="modal-header">';
		$modalhtml .= '<span class="close" onclick="document.getElementById(\'ModalRefund\').style.display=\'none\';">&times;</span>';
		$modalhtml .= '<h3>'.dol_escape_htmltag($langs->trans('MyStoreRefundTitle', $object->ref)).'</h3>';
		$modalhtml .= '</div>';
		$modalhtml .= '<div class="modal-body">';
		$modalhtml .= '<table class="centpercent" style="border-collapse:collapse;">';
		$modalhtml .= '<tr class="liste_titre">';
		$modalhtml .= '<th class="left">'.dol_escape_htmltag($langs->trans('MyStoreRefundProduct')).'</th>';
		$modalhtml .= '<th class="right">'.dol_escape_htmltag($langs->trans('MyStoreRefundUnitPrice')).'</th>';
		$modalhtml .= '<th class="center">'.dol_escape_htmltag($langs->trans('MyStoreRefundQtySold')).'</th>';
		$modalhtml .= '<th class="center">'.dol_escape_htmltag($langs->trans('MyStoreRefundQtyToReturn')).'</th>';
		$modalhtml .= '</tr>';
		$modalhtml .= $rowshtml;
		$modalhtml .= '</table><br>';
		$modalhtml .= '<button type="button" class="block" id="ModalRefundDo">'.dol_escape_htmltag($langs->trans('MyStoreRefundDo')).'</button>';
		$modalhtml .= '<button type="button" class="block" onclick="document.getElementById(\'ModalRefund\').style.display=\'none\';">'.dol_escape_htmltag($langs->trans('Cancel')).'</button>';
		$modalhtml .= '</div></div></div>';

		$mystoreissales = $this->userInSalesGroup($user) ? 'true' : 'false';

		$script = '<script>
(function () {
	// Inject the Refund button independently of the modal, so a modal-init error can
	// never prevent the button from appearing. The core credit-note button is part of
	// the fragment that takepos loads into #poslines via AJAX, so it may not be painted
	// yet when this script first runs - retry for a few seconds until it exists.
	function mystoreInjectRefund(attempts) {
		var cnbtn = $("#poslines").find("button[onclick*=\'ModalCreditNote\'], a[onclick*=\'ModalCreditNote\']").first();
		if (cnbtn.length == 0) {
			if (attempts > 0) { setTimeout(function () { mystoreInjectRefund(attempts - 1); }, 150); }
			return;
		}
		if ($("#mystorerefundbutton").length == 0) {
			cnbtn.after(\' <button id="mystorerefundbutton" type="button">'.dol_escape_js($langs->trans('MyStoreRefund')).'</button>\');
			$("#mystorerefundbutton").on("click", function () { ModalBox("ModalRefund"); });
		}
		// Hide the native "Create credit note" button only for members of the sales group.
		if ('.$mystoreissales.') { cnbtn.hide(); } else { cnbtn.show(); }
	}
	mystoreInjectRefund(20);

	try {
	// (Re)create the refund modal with the data of the invoice currently loaded
	$("#ModalRefund").remove();
	$("body").append('.json_encode($modalhtml).');

	// Touch friendly +/- steppers
	$("#ModalRefund .mystore-refund-step").on("click", function () {
		var input = $(this).closest("td").find(".mystore-refund-qty");
		var val = (parseInt(input.val(), 10) || 0) + parseInt($(this).attr("data-dir"), 10);
		var max = parseInt(input.attr("max"), 10) || 0;
		if (val < 0) { val = 0; }
		if (val > max) { val = max; }
		input.val(val);
	});

	// Submit the refund
	$("#ModalRefundDo").on("click", function () {
		var ids = [], qtys = [], total = 0;
		$("#ModalRefund .mystore-refund-qty").each(function () {
			var q = parseInt($(this).val(), 10) || 0;
			var max = parseInt($(this).attr("max"), 10) || 0;
			if (q > max) { q = max; }
			if (q > 0) {
				ids.push($(this).attr("data-lineid"));
				qtys.push(q);
				total += q * parseFloat($(this).attr("data-puttc"));
			}
		});
		if (ids.length == 0) {
			alert("'.dol_escape_js($langs->trans('MyStoreRefundNothingSelected')).'");
			return;
		}
		var totaltxt = total.toFixed(2) + " '.dol_escape_js($conf->currency).'";
		if (!confirm("'.dol_escape_js($langs->trans('MyStoreRefundConfirm', '%s')).'".replace("%s", totaltxt))) {
			return;
		}
		$("#ModalRefundDo").prop("disabled", true);
		$.ajax({
			type: "POST",
			url: "'.DOL_URL_ROOT.'/takepos/invoice.php",
			dataType: "json",
			data: {
				action: "refundlines",
				token: "'.newToken().'",
				invoiceid: '.((int) $object->id).',
				place: (typeof place === "undefined" ? 0 : place),
				refundlineid: ids,
				refundqty: qtys
			},
			success: function (r) {
				$("#ModalRefundDo").prop("disabled", false);
				if (r && r.ok) {
					document.getElementById("ModalRefund").style.display = "none";
					alert(r.message);
					// Load the created credit note into the POS screen (core history path)
					$("#poslines").load("'.DOL_URL_ROOT.'/takepos/invoice.php?action=history&token='.newToken().'&placeid=" + r.creditnoteid);
				} else {
					alert(r && r.error ? r.error : "Error");
				}
			},
			error: function (xhr) {
				$("#ModalRefundDo").prop("disabled", false);
				alert("Refund error: " + (xhr.responseText || xhr.status));
			}
		});
	});
	} catch (e) {
		if (window.console) { console.error("mystore: refund modal init failed", e); }
	}
})();
</script>';

		$this->resprints = $repaintscript.$script;

		return 0;
	}
}
