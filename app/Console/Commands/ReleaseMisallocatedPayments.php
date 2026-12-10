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
                            {--orphaned : Instead, re-distribute bulk payment amounts left unallocated (e.g. by deleted sells) that are missing from the advance balance}
                            {--dry-run : List what would change without changing anything}';

    /**
     * @var string
     */
    protected $description = 'Moves bulk payment allocations off sells/purchases whose contact changed or whose total dropped below the allocated amount';

    public function handle(TransactionUtil $transactionUtil)
    {
        $dry_run = (bool) $this->option('dry-run');
        $contacts = array_filter((array) $this->option('contact'));

        if ($this->option('orphaned')) {
            return $this->handleOrphaned($transactionUtil, $contacts, $dry_run);
        }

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

    /**
     * Bulk payment amount not allocated to any transaction should equal the
     * contact's advance balance plus advance already spent. Any surplus was
     * orphaned (its allocation was deleted together with a sell/purchase) and
     * is re-distributed, taken from the latest bulk payments first.
     */
    private function handleOrphaned(TransactionUtil $transactionUtil, $contacts, $dry_run)
    {
        $query = DB::table('contacts as c')
            ->select('c.id', 'c.business_id', 'c.balance', DB::raw("COALESCE(NULLIF(c.supplier_business_name, ''), c.name) as contact_name"),
                DB::raw('(SELECT COALESCE(SUM(p.amount - COALESCE((SELECT SUM(k.amount) FROM transaction_payments k WHERE k.parent_id = p.id), 0)), 0)
                    FROM transaction_payments p WHERE p.payment_for = c.id AND p.transaction_id IS NULL AND p.parent_id IS NULL AND p.is_advance = 1) as unallocated'),
                DB::raw("(SELECT COALESCE(SUM(IF(a.is_return = 1, -a.amount, a.amount)), 0)
                    FROM transaction_payments a JOIN transactions t ON t.id = a.transaction_id WHERE t.contact_id = c.id AND a.method = 'advance') as advance_used")
            )
            ->havingRaw('unallocated - advance_used - c.balance > 0.0001');

        if (! empty($this->option('business'))) {
            $query->where('c.business_id', $this->option('business'));
        }
        if (! empty($contacts)) {
            $query->whereIn('c.id', $contacts);
        }

        $rows = [];
        foreach ($query->get() as $contact) {
            $orphaned = round($contact->unallocated - $contact->advance_used - $contact->balance, 4);

            $parents = DB::table('transaction_payments as p')
                ->where('p.payment_for', $contact->id)
                ->whereNull('p.transaction_id')
                ->whereNull('p.parent_id')
                ->where('p.is_advance', 1)
                ->select('p.id', 'p.payment_type', DB::raw('p.amount - COALESCE((SELECT SUM(k.amount) FROM transaction_payments k WHERE k.parent_id = p.id), 0) as free'))
                ->orderBy('p.paid_on', 'desc')->orderBy('p.id', 'desc')
                ->get();

            $released = ['sell' => [], 'purchase' => []];
            foreach ($parents as $parent) {
                if ($orphaned <= 0) {
                    break;
                }
                if ($parent->free <= 0) {
                    continue;
                }
                $amount = min($orphaned, $parent->free);
                $type = $parent->payment_type == 'debit' ? 'purchase' : 'sell';
                $released[$type][$parent->id] = $amount;
                $orphaned = round($orphaned - $amount, 4);
                $rows[] = [$contact->id, $contact->contact_name, $parent->id, $amount];
            }

            if (! $dry_run) {
                DB::beginTransaction();
                try {
                    foreach ($released as $type => $amounts) {
                        $transactionUtil->redistributeBulkPaymentAmounts($amounts, $type);
                    }
                    DB::commit();
                } catch (\Exception $e) {
                    DB::rollBack();
                    $this->error("Contact {$contact->id}: ".$e->getMessage());
                }
            }
        }

        $this->table(['Contact', 'Name', 'Bulk payment', 'Re-distributed'], $rows);
        $this->info(($dry_run ? '[dry run] ' : '').count($rows).' amount(s), total '.array_sum(array_column($rows, 3)));
    }
}
