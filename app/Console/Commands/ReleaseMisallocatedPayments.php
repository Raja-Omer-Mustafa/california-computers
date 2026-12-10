<?php

namespace App\Console\Commands;

use App\Transaction;
use App\Utils\TransactionUtil;
use DB;
use Illuminate\Console\Command;

class ReleaseMisallocatedPayments extends Command
{
    /**
     * @var string
     */
    protected $signature = 'pos:releaseMisallocatedPayments
                            {--business= : Only this business id}
                            {--contact=* : Only transactions paid by or belonging to these contact ids}
                            {--dry-run : List what would change without changing anything}';

    /**
     * @var string
     */
    protected $description = 'Moves bulk payment allocations off sells/purchases whose contact changed or whose total dropped below the allocated amount';

    public function handle(TransactionUtil $transactionUtil)
    {
        $dry_run = (bool) $this->option('dry-run');
        $contacts = array_filter((array) $this->option('contact'));

        $query = Transaction::whereIn('transactions.type', ['sell', 'purchase'])
            ->where('transactions.status', '!=', 'draft')
            ->whereExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('transaction_payments as tp')
                    ->whereColumn('tp.transaction_id', 'transactions.id')
                    ->whereNotNull('tp.parent_id');
            });

        if (! empty($this->option('business'))) {
            $query->where('transactions.business_id', $this->option('business'));
        }

        if (! empty($contacts)) {
            $query->where(function ($q) use ($contacts) {
                $q->whereIn('transactions.contact_id', $contacts)
                    ->orWhereExists(function ($sq) use ($contacts) {
                        $sq->select(DB::raw(1))
                            ->from('transaction_payments as tp2')
                            ->whereColumn('tp2.transaction_id', 'transactions.id')
                            ->whereNotNull('tp2.parent_id')
                            ->whereIn('tp2.payment_for', $contacts);
                    });
            });
        }

        $rows = [];
        foreach ($query->orderBy('transactions.id')->get() as $transaction) {
            DB::beginTransaction();
            try {
                $released = $transactionUtil->releaseMisallocatedBulkPayments($transaction, $dry_run);
                DB::commit();
            } catch (\Exception $e) {
                DB::rollBack();
                $this->error("Transaction {$transaction->id}: ".$e->getMessage());

                continue;
            }

            foreach ($released as $parent_id => $amount) {
                $rows[] = [$transaction->id, $transaction->type, $transaction->invoice_no ?: $transaction->ref_no,
                    $transaction->contact_id, $parent_id, $amount, ];
            }
        }

        $this->table(['Transaction', 'Type', 'Invoice/Ref', 'Contact', 'Bulk payment', 'Released'], $rows);
        $this->info(($dry_run ? '[dry run] ' : '').count($rows).' allocation(s), total '.array_sum(array_column($rows, 5)));
    }
}
