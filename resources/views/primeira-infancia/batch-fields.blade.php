<div class="pi-batch-fields">
    <label>Mês de referência <input type="month" name="reference_month" value="{{ $month }}" required></label>
    @if ($role === 'education')
        <label>Data do recebimento <input name="received_on" value="{{ $date }}" maxlength="10" placeholder="DD/MM/AAAA" required></label>
        <label>Forma de recebimento
            <select name="receipt_method" required>
                @foreach (\App\PrimeiraInfancia\Intake::RECEIPT_METHODS as $code => $label)
                    <option value="{{ $code }}" @selected($method === $code)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
    @else
        <label>Data do envio <input name="sent_on" value="{{ $date }}" maxlength="10" placeholder="DD/MM/AAAA" required></label>
    @endif
</div>
