<?php

namespace App\Models\Reports;

use Config\OSPOS;
use CodeIgniter\Database\BaseBuilder;

abstract class Summary_report extends Report
{
    protected string $taxesSubquerySql = '';
    protected string $paymentsSubquerySql = '';

    /**
     * Private interface implementing the core basic functionality for all reports
     */
    private function commonSelect(array $inputs, BaseBuilder &$builder): void
    {
        $config = config(OSPOS::class)->settings;
        $decimals = totals_decimals();

        // 1. Build Taxes Subquery (replacing temporary table sales_items_taxes_temp)
        $taxesSubquery = $this->db->table('sales_items_taxes AS sales_items_taxes')
            ->select('sales_items_taxes.sale_id AS sale_id, sales_items_taxes.item_id AS item_id, sales_items_taxes.line AS line, SUM(ROUND(sales_items_taxes.item_tax_amount, ' . $decimals . ')) AS tax')
            ->join('sales AS sales', 'sales.sale_id = sales_items_taxes.sale_id', 'inner')
            ->join('sales_items AS sales_items', 'sales_items.sale_id = sales_items_taxes.sale_id AND sales_items.line = sales_items_taxes.line', 'inner');

        if (empty($config['date_or_time_format'])) {
            $taxesSubquery->where('DATE(sales.sale_time) BETWEEN ' . $this->db->escape($inputs['start_date']) . ' AND ' . $this->db->escape($inputs['end_date']));
        } else {
            $taxesSubquery->where('sales.sale_time BETWEEN ' . $this->db->escape(rawurldecode($inputs['start_date'])) . ' AND ' . $this->db->escape(rawurldecode($inputs['end_date'])));
        }
        $taxesSubquery->groupBy('sale_id, item_id, line');
        $this->taxesSubquerySql = $taxesSubquery->getCompiledSelect();

        // 2. Build Payments Subquery (replacing temporary table sales_payments_temp)
        $paymentsSubquery = $this->db->table('sales_payments AS payments')
            ->select('payments.sale_id AS sale_id, 
                SUM(CASE WHEN payments.cash_adjustment = 0 THEN payments.payment_amount ELSE 0 END) AS sale_payment_amount,
                SUM(CASE WHEN payments.cash_adjustment = 1 THEN payments.payment_amount ELSE 0 END) AS sale_cash_adjustment,
                SUM(payments.cash_refund) AS sale_cash_refund,
                GROUP_CONCAT(CONCAT(payments.payment_type, " ", (payments.payment_amount - payments.cash_refund)) SEPARATOR ", ") AS payment_type')
            ->join('sales AS sales', 'sales.sale_id = payments.sale_id', 'inner');

        if (empty($config['date_or_time_format'])) {
            $paymentsSubquery->where('DATE(sales.sale_time) BETWEEN ' . $this->db->escape($inputs['start_date']) . ' AND ' . $this->db->escape($inputs['end_date']));
        } else {
            $paymentsSubquery->where('sales.sale_time BETWEEN ' . $this->db->escape(rawurldecode($inputs['start_date'])) . ' AND ' . $this->db->escape(rawurldecode($inputs['end_date'])));
        }
        $paymentsSubquery->groupBy('sale_id');
        $this->paymentsSubquerySql = $paymentsSubquery->getCompiledSelect();

        $salePrice = 'CASE WHEN sales_items.discount_type = ' . PERCENT
            . " THEN sales_items.quantity_purchased * sales_items.item_unit_price - ROUND(sales_items.quantity_purchased * sales_items.item_unit_price * sales_items.discount / 100, $decimals) "
            . 'ELSE sales_items.quantity_purchased * (sales_items.item_unit_price - sales_items.discount) END';

        $saleCost = 'SUM(sales_items.item_cost_price * sales_items.quantity_purchased)';
        $salesTax = "IFNULL(SUM(sales_items_taxes.tax), 0)";

        $cashAdjustment = 'IFNULL(SUM(payments.sale_cash_adjustment), 0)';

        if ($config['tax_included']) {
            $saleTotal = "ROUND(SUM($salePrice), $decimals) + $cashAdjustment";
            $saleSubtotal = "$saleTotal - $salesTax";
        } else {
            $saleSubtotal = "ROUND(SUM($salePrice), $decimals) + $cashAdjustment";
            $saleTotal = "ROUND(SUM($salePrice), $decimals) + $salesTax + $cashAdjustment";
        }

        $builder->select("
                IFNULL($saleSubtotal, $saleTotal) AS subtotal,
                $salesTax AS tax,
                IFNULL($saleTotal, $saleSubtotal) AS total,
                $saleCost AS cost,
                (IFNULL($saleSubtotal, $saleTotal) - $saleCost) AS profit
        ");
    }

    /**
     * @param BaseBuilder $builder
     * @return void
     */
    private function commonFrom(BaseBuilder &$builder): void
    {
        $builder->join('sales AS sales', 'sales_items.sale_id = sales.sale_id', 'inner');
        $builder->join(
            '(' . $this->taxesSubquerySql . ') AS sales_items_taxes',
            'sales_items.sale_id = sales_items_taxes.sale_id AND sales_items.item_id = sales_items_taxes.item_id AND sales_items.line = sales_items_taxes.line',
            'left outer'
        );
        $builder->join('(' . $this->paymentsSubquerySql . ') AS payments', 'sales.sale_id = payments.sale_id', 'LEFT OUTER');
    }

    /**
     * @param array $inputs
     * @param BaseBuilder $builder
     * @return void
     */
    private function commonWhere(array $inputs, BaseBuilder &$builder): void
    {
        $config = config(OSPOS::class)->settings;

        if (empty($config['date_or_time_format'])) {
            $builder->where('DATE(sales.sale_time) BETWEEN ' . $this->db->escape($inputs['start_date']) . ' AND ' . $this->db->escape($inputs['end_date']));
        } else {
            $builder->where('sales.sale_time BETWEEN ' . $this->db->escape(rawurldecode($inputs['start_date'])) . ' AND ' . $this->db->escape(rawurldecode($inputs['end_date'])));
        }

        if ($inputs['location_id'] != 'all') {
            $builder->where('sales_items.item_location', $inputs['location_id']);
        }

        if ($inputs['sale_type'] == 'complete') {
            $builder->where('sales.sale_status', COMPLETED);
            $builder->groupStart();
            $builder->where('sales.sale_type', SALE_TYPE_POS);
            $builder->orWhere('sales.sale_type', SALE_TYPE_INVOICE);
            $builder->orWhere('sales.sale_type', SALE_TYPE_RETURN);
            $builder->groupEnd();
        } elseif ($inputs['sale_type'] == 'sales') {
            $builder->where('sales.sale_status', COMPLETED);
            $builder->groupStart();
            $builder->where('sales.sale_type', SALE_TYPE_POS);
            $builder->orWhere('sales.sale_type', SALE_TYPE_INVOICE);
            $builder->groupEnd();
        } elseif ($inputs['sale_type'] == 'quotes') {
            $builder->where('sales.sale_status', SUSPENDED);
            $builder->where('sales.sale_type', SALE_TYPE_QUOTE);
        } elseif ($inputs['sale_type'] == 'work_orders') {
            $builder->where('sales.sale_status', SUSPENDED);
            $builder->where('sales.sale_type', SALE_TYPE_WORK_ORDER);
        } elseif ($inputs['sale_type'] == 'canceled') {
            $builder->where('sales.sale_status', CANCELED);
        } elseif ($inputs['sale_type'] == 'returns') {
            $builder->where('sales.sale_status', COMPLETED);
            $builder->where('sales.sale_type', SALE_TYPE_RETURN);
        }
    }

    /**
     * Protected class interface implemented by derived classes where required
     */
    abstract protected function getDataColumnsInternal(): array;

    /**
     * @param array $inputs
     * @param BaseBuilder $builder
     * @return void
     */
    protected function selectInternal(array $inputs, BaseBuilder &$builder): void
    {
        $this->commonSelect($inputs, $builder);
    }

    /**
     * @param BaseBuilder $builder
     * @return void
     */
    protected function fromInternal(BaseBuilder &$builder): void
    {
        $this->commonFrom($builder);
    }

    /**
     * @param array $inputs
     * @param BaseBuilder $builder
     * @return void
     */
    protected function whereInternal(array $inputs, BaseBuilder &$builder): void
    {
        $this->commonWhere($inputs, $builder);
    }

    /**
     * @param BaseBuilder $builder
     * @return void
     */
    protected function groupOrderInternal(BaseBuilder &$builder): void {}

    /**
     * Public interface implementing the base abstract class,
     * in general it should not be extended unless there is a valid reason
     * like a non sale report (e.g. expenses)
     */

    public function getDataColumns(): array
    {
        return $this->getDataColumnsInternal();
    }

    /**
     * @param array $inputs
     * @return array
     */
    public function getData(array $inputs): array
    {
        $builder = $this->db->table('sales_items AS sales_items');

        $this->selectInternal($inputs, $builder);
        $this->fromInternal($builder);
        $this->whereInternal($inputs, $builder);
        $this->groupOrderInternal($builder);

        return $builder->get()->getResultArray();
    }

    /**
     * @param array $inputs
     * @return array
     */
    public function getSummaryData(array $inputs): array
    {
        $builder = $this->db->table('sales_items AS sales_items');

        $this->commonSelect($inputs, $builder);
        $this->commonFrom($builder);
        $this->whereInternal($inputs, $builder);

        return $builder->get()->getRowArray();
    }
}
