<tr>
    <th scope="row" data-pi-number>{{ $number }}</th>
    <td><input aria-label="Nome da criança, linha {{ $number }}" name="rows[{{ $number }}][nome_crianca]" maxlength="180" data-pi-cell></td>
    <td><input aria-label="Nascimento, linha {{ $number }}" name="rows[{{ $number }}][data_nascimento]" maxlength="10" placeholder="DD/MM/AAAA" data-pi-cell></td>
    <td><input aria-label="Responsável, linha {{ $number }}" name="rows[{{ $number }}][responsavel]" maxlength="180" data-pi-cell></td>
    <td><input aria-label="Telefone, linha {{ $number }}" type="tel" name="rows[{{ $number }}][telefone]" maxlength="30" data-pi-cell></td>
    <td>
        <select aria-label="Território, linha {{ $number }}" name="rows[{{ $number }}][bairro]" data-pi-cell>
            <option value="{{ \App\PrimeiraInfancia\Intake::OTHER }}">Outro / não informado</option>
            @foreach ($territories as $territory)
                <option value="{{ $territory }}">{{ \App\PrimeiraInfancia\Intake::territoryLabel($territory) }}</option>
            @endforeach
        </select>
    </td>
    <td><input aria-label="Endereço, linha {{ $number }}" name="rows[{{ $number }}][endereco]" maxlength="300" data-pi-cell></td>
    <td>
        <select aria-label="Situação, linha {{ $number }}" name="rows[{{ $number }}][situacao]" data-pi-cell>
            @foreach (\App\PrimeiraInfancia\Intake::REASONS as $code => $label)
                <option value="{{ $code }}">{{ $label }}</option>
            @endforeach
        </select>
    </td>
    <td><input aria-label="Outra situação, linha {{ $number }}" name="rows[{{ $number }}][outra_situacao]" maxlength="300" data-pi-cell></td>
    <td><input aria-label="NIS, linha {{ $number }}" name="rows[{{ $number }}][nis]" inputmode="numeric" maxlength="11" data-pi-cell></td>
</tr>
