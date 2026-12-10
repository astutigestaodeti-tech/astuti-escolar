<section class="folha">
    <div class="folha-corpo">
        <p><strong>Esta lista vale somente para o dia da emissão.</strong> Atualize a consulta se houver mudança.</p>
        <p>A ausência de um estudante nesta lista não significa ausência de restrição alimentar. Em caso de dúvida, consulte a direção e a nutricionista responsável.</p>
        <p>Recolha e descarte a folha de forma segura após o uso.</p>
    </div>
</section>
@forelse ($consulta['alunos'] as $aluno)
    <section class="folha cozinha-aluno">
        <div class="folha-corpo">
            <h2>{{ $aluno['nome'] }}</h2>
            <p><strong>Turma:</strong> {{ $aluno['turma'] }}</p>
            @if ($aluno['identificacao_ambigua'])
                <p class="cozinha-alerta">Atenção: identificação semelhante na turma. Confira a identificação do estudante.</p>
            @endif
            <ul>
                @foreach ($aluno['itens'] as $item)
                    <li><strong>{{ $item['acao'] }}:</strong> {{ $item['rotulo'] }}</li>
                @endforeach
            </ul>
        </div>
    </section>
@empty
    <section class="folha"><div class="folha-corpo"><p>Nenhuma orientação alimentar confirmada e vigente disponível nesta consulta.</p></div></section>
@endforelse
