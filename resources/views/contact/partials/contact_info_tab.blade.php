<span id="view_contact_page"></span>
<div class="row">
    <div class="col-md-12">
        <div class="col-sm-3">
            @include('contact.contact_basic_info')
        </div>
        <div class="col-sm-3 mt-56">
            @include('contact.contact_more_info')
        </div>
        @if( $contact->type != 'customer')
            <div class="col-sm-3 mt-56">
                @include('contact.contact_tax_info')
            </div>
        @endif
        {{--
        <div class="col-sm-3 mt-56">
            @include('contact.contact_payment_info') 
        </div>
        @if( $contact->type == 'customer' || $contact->type == 'both')
            <div class="col-sm-3 @if($contact->type != 'both') mt-56 @endif">
                <strong>@lang('lang_v1.total_sell_return')</strong>
                <p class="text-muted">
                    <span class="display_currency" data-currency_symbol="true">
                    {{ $contact->total_sell_return }}</span>
                </p>
                <strong>@lang('lang_v1.total_sell_return_due')</strong>
                <p class="text-muted">
                    <span class="display_currency" data-currency_symbol="true">
                    {{ $contact->total_sell_return -  $contact->total_sell_return_paid }}</span>
                </p>
            </div>
        @endif
        --}}

        <div class="clearfix"></div>
        <div class="col-sm-12 text-right">
            @if(in_array($contact->type, ['both', 'customer']) && auth()->user()->can('sell.payments'))
                <a href="{{action([\App\Http\Controllers\TransactionPaymentController::class, 'getPayContactDue'], [$contact->id])}}?type=sell" class="pay_sale_due tw-dw-btn tw-dw-btn-primary tw-text-white tw-dw-btn-sm tw-m-2"><i class="fas fa-money-bill-alt" aria-hidden="true"></i> @lang('lang_v1.pay')@if($contact->type == 'both') (@lang('contact.customer'))@endif</a>
            @endif
            @if(in_array($contact->type, ['both', 'supplier']) && auth()->user()->can('purchase.payments'))
                <a href="{{action([\App\Http\Controllers\TransactionPaymentController::class, 'getPayContactDue'], [$contact->id])}}?type=purchase" class="pay_purchase_due tw-dw-btn tw-dw-btn-primary tw-text-white tw-dw-btn-sm tw-m-2"><i class="fas fa-money-bill-alt" aria-hidden="true"></i> @lang('lang_v1.pay')@if($contact->type == 'both') (@lang('purchase.supplier'))@endif</a>
            @endif
            <button type="button" class="tw-dw-btn tw-dw-btn-primary tw-text-white tw-dw-btn-sm tw-m-2" data-toggle="modal" data-target="#add_discount_modal">@lang('lang_v1.add_discount')</button>
        </div>
    </div>
</div>
