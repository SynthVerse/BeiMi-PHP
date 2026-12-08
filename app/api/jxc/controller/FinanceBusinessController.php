<?php

namespace app\api\jxc\controller;

use app\api\jxc\logic\{FinanceBusinessLogic, FinanceBusinessException, FinanceEvidence, FinanceValue};

class FinanceBusinessController extends BaseJxcController
{
    public function catalog() { return $this->data(FinanceBusinessLogic::catalog()); }
    public function lists() { return $this->respond(FinanceBusinessLogic::lists($this->request->get())); }
    public function detail() { return $this->respond(FinanceBusinessLogic::detail($this->request->get())); }
    public function options() { return $this->respond(FinanceBusinessLogic::options($this->request->get())); }
    public function historyPurchaseOptions() { return $this->respond(FinanceBusinessLogic::historyPurchaseOptions($this->request->get())); }
    public function historyPurchaseConfirm() { return $this->respond(FinanceBusinessLogic::historyPurchaseConfirm($this->request->post())); }
    public function closingChecklist() { return $this->respond(FinanceBusinessLogic::closingChecklist($this->request->get())); }
    public function monthlyReport() { return $this->respond(FinanceBusinessLogic::monthlyReport($this->request->get())); }
    public function prepareReportExport() { return $this->respond(FinanceBusinessLogic::reportExport('prepare', $this->request->post())); }
    public function reportTrace() { return $this->respond(FinanceBusinessLogic::reportTrace($this->request->get())); }
    public function reportExportContent() { return $this->respond(FinanceBusinessLogic::reportExport('content', $this->request->get()))->header(['Cache-Control' => 'private, no-store', 'Pragma' => 'no-cache']); }
    public function periodPreview() { return $this->respond(FinanceBusinessLogic::periodAction('preview', $this->request->get())); }
    public function closePeriod() { return $this->respond(FinanceBusinessLogic::periodAction('close', $this->request->post())); }
    public function periodHistory() { return $this->respond(FinanceBusinessLogic::periodAction('history', $this->request->get())); }
    public function periodDetail() { return $this->respond(FinanceBusinessLogic::periodAction('detail', $this->request->get())); }
    public function periodFollowups() { return $this->respond(FinanceBusinessLogic::periodAction('followups', $this->request->get())); }
    public function subjects() { return $this->respond(FinanceBusinessLogic::subjects($this->request->get())); }
    public function salesOutput() { return $this->salesOutputAction('document', $this->request->get()); }
    public function prepareSalesPrint() { return $this->salesOutputAction('prepare', $this->request->post()); }
    public function salesPrintReceipt() { return $this->salesOutputAction('receipt', $this->request->post()); }
    public function salesPrintStatus() { return $this->salesOutputAction('status', $this->request->get()); }
    private function salesOutputAction(string $method, array $params)
    {
        try { return $this->data(\app\api\jxc\logic\FinanceSalesOutput::$method($params)); }
        catch (\DomainException $error) { return $this->fail($error->getMessage(), $error instanceof FinanceBusinessException ? $error->details() : []); }
    }
    public function salesSources()
    {
        try { return $this->data(\app\api\jxc\logic\FinanceCustomers::salesSources($this->request->get())); }
        catch (\DomainException $error) { return $this->fail($error->getMessage(), $error instanceof FinanceBusinessException ? $error->details() : []); }
    }
    public function saveSalesTerms()
    {
        try { return $this->data(\app\api\jxc\logic\FinanceSalesRules::save($this->request->post())); }
        catch (\DomainException $error) { return $this->fail($error->getMessage(), $error instanceof FinanceBusinessException ? $error->details() : []); }
    }
    public function saveSalesPrecision()
    {
        try { return $this->data(\app\api\jxc\logic\FinanceSalesPrecision::save($this->request->post())); }
        catch (\DomainException $error) { return $this->fail($error->getMessage(), $error instanceof FinanceBusinessException ? $error->details() : []); }
    }
    public function action()
    {
        $params = $this->businessPost();
        return $this->respond(FinanceBusinessLogic::action((string)$this->request->post('action', ''), $params));
    }
    public function preview()
    {
        try { return $this->data(\app\api\jxc\logic\FinancePreview::calculate($this->businessPost())); }
        catch (\DomainException $error) { return $this->fail($error->getMessage(), $error instanceof FinanceBusinessException ? $error->details() : []); }
    }
    private function businessPost(): array
    {
        $params = $this->request->post();
        $raw = $this->request->post(false);
        // 保留需要严格校验的 JSON 标记，普通文本仍使用请求过滤器。
        if (array_key_exists('continue_later', $raw)) { $params['continue_later'] = $raw['continue_later']; }
        if (is_array($raw['payload'] ?? null)) {
            foreach (['pending_source_confirmed', 'funds_verified', 'claim_verified', 'material_verified'] as $field) {
                if (array_key_exists($field, $raw['payload'])) {
                    $params['payload'][$field] = $raw['payload'][$field];
                }
            }
            // 采购确认只恢复原生整数，避免浮点 1.0 被存储 JSON 折叠为已确认的整数 1。
            if (is_int($raw['payload']['supplier_confirmed'] ?? null)) {
                $params['payload']['supplier_confirmed'] = $raw['payload']['supplier_confirmed'];
            }
            if (is_array($raw['payload']['lines'] ?? null)) {
                foreach ($raw['payload']['lines'] as $index => $line) {
                    foreach (['arrival_difference_confirmed', 'difference_confirmed'] as $field) {
                        if (is_array($line) && is_int($line[$field] ?? null)) {
                            $params['payload']['lines'][$index][$field] = $line[$field];
                        }
                    }
                }
            }
        }
        return $params;
    }
    public function customerBalances() { return $this->customerRead('lists'); }
    public function customerBalanceDetail() { return $this->customerRead('detail'); }
    public function customerSource() { return $this->customerRead('source'); }
    public function statements() { return $this->statementRead('lists'); }
    public function supplierBalances() { return $this->supplierRead('lists'); }
    public function supplierBalanceDetail() { return $this->supplierRead('detail'); }
    public function orderBills()
    {
        try { return $this->data(\app\api\jxc\logic\FinanceOrderBills::read($this->request->get())); }
        catch (\DomainException $error) { return $this->fail($error->getMessage(), $error instanceof FinanceBusinessException ? $error->details() : []); }
    }
    private function supplierRead(string $method)
    {
        try { return $this->data(\app\api\jxc\logic\FinanceSupplierBalances::$method($this->request->get())); }
        catch (\DomainException $error) { return $this->fail($error->getMessage(), $error instanceof FinanceBusinessException ? $error->details() : []); }
    }
    public function statementDetail() { return $this->statementRead('detail'); }
    public function overdueTodos() { return $this->overdueRead('lists'); }
    public function overdueHistory() { return $this->overdueRead('history'); }
    private function overdueRead(string $method)
    {
        try { return $this->data(\app\api\jxc\logic\FinanceOverdue::$method($this->request->get())); }
        catch (\DomainException $error) { return $this->fail($error->getMessage(), $error instanceof FinanceBusinessException ? $error->details() : []); }
    }
    public function statementAction()
    {
        try { return $this->data(\app\api\jxc\logic\FinanceStatements::action((string)$this->request->post('action', ''), $this->request->post())); }
        catch (\DomainException $error) { return $this->fail($error->getMessage(), $error instanceof FinanceBusinessException ? $error->details() : []); }
    }
    private function statementRead(string $method)
    {
        try { return $this->data(\app\api\jxc\logic\FinanceStatements::$method($this->request->get())); }
        catch (\DomainException $error) { return $this->fail($error->getMessage(), $error instanceof FinanceBusinessException ? $error->details() : []); }
    }
    private function customerRead(string $method)
    {
        try { return $this->data(\app\api\jxc\logic\FinanceCustomerBalances::$method($this->request->get())); }
        catch (\DomainException $error) { return $this->fail($error->getMessage(), $error instanceof FinanceBusinessException ? $error->details() : []); }
    }
    public function evidence()
    {
        try {
            return $this->data(FinanceEvidence::save(FinanceValue::text($this->request->post('type', ''), 40), $this->request->file('file')));
        } catch (\Exception $error) { return $this->fail($error->getMessage(), $error instanceof FinanceBusinessException ? $error->details() : []); }
    }
    public function evidenceContent()
    {
        try { return $this->data(FinanceEvidence::content(FinanceValue::id($this->request->get('id', 0))))->header(['Cache-Control' => 'private, no-store', 'Pragma' => 'no-cache']); }
        catch (\DomainException $error) { return $this->fail($error->getMessage(), $error instanceof FinanceBusinessException ? $error->details() : []); }
    }
    private function respond(array|false $result) { return $result === false ? $this->fail(FinanceBusinessLogic::getError(), FinanceBusinessLogic::getReturnData() ?: []) : $this->data($result); }
}
