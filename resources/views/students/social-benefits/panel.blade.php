@can('manageSocialBenefits', [$school, $municipality])
    <section class="folha cartao"
             aria-labelledby="titulo-cadastro-social">
        <div class="folha-corpo">
            <h2 id="titulo-cadastro-social">
                Cadastro social
            </h2>

            <p>
                Informações opcionais do Bolsa Família.
                A consulta e a atualização exigem confirmação
                recente do segundo fator de autenticação.
            </p>

            <a class="botao secundario"
               href="{{ route('school.students.social-benefits.edit', [
                   'municipio' => $municipality->slug,
                   'escola' => $school->id,
                   'aluno' => $student->id,
               ]) }}">
                Consultar cadastro social
            </a>
        </div>
    </section>
@endcan
