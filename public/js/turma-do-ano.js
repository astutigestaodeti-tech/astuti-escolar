// Cadastro do aluno: a lista de turmas mostra só as do ano letivo escolhido.
// Ao trocar o ano, a turma de outro ano é limpa. O servidor confere de novo.
const ano = document.getElementById('school_year_id');
const turma = document.getElementById('school_class_id');
if (ano && turma) {
    const ajuda = document.getElementById('turma-ajuda');
    const aplicar = (avisar) => {
        let limpou = false;
        for (const opcao of turma.querySelectorAll('option[data-ano-letivo]')) {
            const doAno = ano.value !== '' && opcao.dataset.anoLetivo === ano.value;
            opcao.hidden = !doAno;
            opcao.disabled = !doAno;
            if (!doAno && opcao.selected) {
                opcao.selected = false;
                limpou = true;
            }
        }
        if (limpou) turma.value = '';
        if (avisar && limpou && ajuda) ajuda.textContent = 'A turma escolhida era de outro ano letivo e foi retirada. Escolha uma turma do ano novo.';
    };
    aplicar(false);
    ano.addEventListener('change', () => aplicar(true));
}
