# Saneamento de início dos vínculos fictícios de Monte Sereno

Somente na instalação de desenvolvimento de Monte Sereno (APP_ENV=local, bancos locais astuti_platform_dev e astuti_monte_sereno_dev, cadastro municipal ativo e timbre fictício reservado). Não há argumento de município ou banco. Se a identidade não puder ser comprovada, o comando recusa a operação. Não executar na instalação de uma Prefeitura real.

Prévia (padrão, transação somente leitura):

    php artisan astuti:demo-sanar-inicio-vinculos

Aplicação, após revisar a prévia e obter autorização operacional, em janela sem lançamentos:

    php artisan astuti:demo-sanar-inicio-vinculos --aplicar

O comando usa a data de início do ano do próprio vínculo. Vínculos já datados não são candidatos. Inconsistências, arquivados, chamadas fora do ano ou sem titularidade inequívoca e fronteiras de transferência pendentes ficam para conferência manual. O destino sem data de início nunca é retroagido. Uma raiz de transferência comprovada pode ser saneada se a fronteira estiver limpa.

A aplicação recalcula a prévia dentro de uma transação SERIALIZABLE, com SELECT FOR UPDATE nos vínculos candidatos em ordem de ID e lock_timeout de 5 segundos; se houver conflito de serialização ou bloqueio, aborta sem alteração. Nenhuma chamada, nota, resultado, publicação, snapshot ou documento é gravado pelo comando. A saída mostra apenas UUID do vínculo e data proposta ou motivo padronizado. A autoria técnica é o UUID d85a22d4-21bc-4d13-8a8e-2840e66e617f (rotina_saneamento_ficticio), não uma conta de usuário. A auditoria automática do modelo registra antes/depois; o resumo registra a regra, os totais e a distribuição de motivos. Se nenhum vínculo for elegível, não há evento novo nem outra gravação, inclusive na segunda execução.

Sem migração. Não executar automaticamente durante implantação.
