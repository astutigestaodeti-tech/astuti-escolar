// Lista de espera: mostra só os campos da situação escolhida (convocação ou desistência).
(() => {
    const select = document.getElementById('new_status');
    if (!select) return;
    const grupos = document.querySelectorAll('.lista-espera-campos-situacao');
    const atualizar = () => {
        grupos.forEach((grupo) => {
            const ativo = grupo.dataset.situacao === select.value;
            grupo.hidden = !ativo;
            grupo.querySelectorAll('select, input').forEach((campo) => { campo.required = ativo; });
        });
    };
    select.addEventListener('change', atualizar);
    atualizar();
})();
