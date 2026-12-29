{{-- Returns and ledger discounts deducted from the due amount, same as in contact ledger --}}
@if($contact_details->total_return > 0)
    <strong>@lang('lang_v1.total_' . $return_type): </strong><span class="display_currency" data-currency_symbol="true">{{ $contact_details->total_return }}</span><br>
@endif
@if($contact_details->total_return_paid > 0)
    <strong>@lang('lang_v1.total_' . $return_type . '_paid'): </strong><span class="display_currency" data-currency_symbol="true">{{ $contact_details->total_return_paid }}</span><br>
@endif
@if($contact_details->total_ledger_discount > 0)
    <strong>@lang('lang_v1.ledger_discount'): </strong><span class="display_currency" data-currency_symbol="true">{{ $contact_details->total_ledger_discount }}</span><br>
@endif
<strong>@lang('lang_v1.balance_due'): </strong><span class="display_currency" data-currency_symbol="true">{{ $net_due }}</span>
