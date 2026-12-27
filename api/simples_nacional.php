<?php
/**
 * Simples Nacional na reforma tributária (2027 e 2028) e comparação "antes e depois" — Tech Wolf
 *
 * Tabelas: Anexos I a V da LC 123/2006 com a redação dos Anexos XVIII a XXII da LC 214/2025,
 * reproduzidos na Resolução CGSN nº 196/2026 (vigência de 1º/1/2027 a 31/12/2028).
 * Incluído por simulador.php; não responde sozinho.
 */

declare(strict_types=1);

if (!defined('SR_INTERNO')) {
    http_response_code(404);
    exit;
}

/**
 * Por anexo: faixas [limite RBT12, alíquota nominal %, valor a deduzir R$],
 * partilha (% do DAS) de CBS, IBS e do tributo local (ICMS ou ISS) por faixa,
 * e, para os Anexos III e IV, o teto de 5% do ISS na 5ª faixa.
 */
const SN_ANEXOS = [
    'I' => [
        'nome' => 'Anexo I: comércio',
        'local' => 'ICMS',
        'faixas' => [[180000, 4.00, 0], [360000, 7.30, 5940], [720000, 9.50, 13860], [1800000, 10.70, 22500], [3600000, 14.30, 87300], [4800000, 18.90, 378000]],
        'cbs' => [15.33, 15.33, 15.33, 15.33, 15.33, 34.02],
        'ibs' => [0.17, 0.17, 0.17, 0.17, 0.17, 0.00],
        'localPct' => [34.00, 34.00, 33.50, 33.50, 33.50, 0.00],
    ],
    'II' => [
        'nome' => 'Anexo II: indústria',
        'local' => 'ICMS',
        'faixas' => [[180000, 4.50, 0], [360000, 7.80, 5940], [720000, 10.00, 13860], [1800000, 11.20, 22500], [3600000, 14.70, 85500], [4800000, 29.90, 720000]],
        'cbs' => [13.85, 13.85, 13.85, 13.85, 13.85, 25.22],
        'ibs' => [0.15, 0.15, 0.15, 0.15, 0.15, 0.00],
        'localPct' => [32.00, 32.00, 32.00, 32.00, 32.00, 0.00],
    ],
    'III' => [
        'nome' => 'Anexo III: serviços (inclui Anexo V com fator R de 28% ou mais)',
        'local' => 'ISS',
        'faixas' => [[180000, 6.00, 0], [360000, 11.20, 9360], [720000, 13.50, 17640], [1800000, 16.00, 35640], [3600000, 21.00, 125640], [4800000, 32.90, 648000]],
        'cbs' => [15.43, 16.91, 16.41, 16.41, 15.43, 19.29],
        'ibs' => [0.17, 0.19, 0.19, 0.19, 0.17, 0.00],
        'localPct' => [33.50, 32.00, 32.50, 32.50, 33.50, 0.00],
        // 5ª faixa: ISS efetivo máximo de 5%; acima de 14,92537% a diferença vai para os demais tributos
        'tetoIss' => ['acima' => 14.92537, 'cbs' => 23.20, 'ibs' => 0.26],
    ],
    'IV' => [
        'nome' => 'Anexo IV: serviços com CPP fora do DAS (limpeza, vigilância, obras, advocacia)',
        'local' => 'ISS',
        'faixas' => [[180000, 4.50, 0], [360000, 9.00, 8100], [720000, 10.20, 12420], [1800000, 14.00, 39780], [3600000, 22.00, 183780], [4800000, 32.90, 828000]],
        'cbs' => [21.26, 24.73, 23.74, 22.75, 21.76, 24.70],
        'ibs' => [0.24, 0.27, 0.26, 0.25, 0.24, 0.00],
        'localPct' => [44.50, 40.00, 40.00, 40.00, 40.00, 0.00],
        'tetoIss' => ['acima' => 12.5, 'cbs' => 36.27, 'ibs' => 0.40],
    ],
    'V' => [
        'nome' => 'Anexo V: serviços intelectuais com fator R abaixo de 28%',
        'local' => 'ISS',
        'faixas' => [[180000, 15.50, 0], [360000, 18.00, 4500], [720000, 19.50, 9900], [1800000, 20.50, 17100], [3600000, 23.00, 62100], [4800000, 30.40, 540000]],
        'cbs' => [16.96, 16.96, 17.95, 18.94, 16.96, 19.78],
        'ibs' => [0.19, 0.19, 0.20, 0.21, 0.19, 0.00],
        'localPct' => [14.00, 17.00, 19.00, 21.00, 23.50, 0.00],
    ],
];

const SN_FONTE = 'Anexos I a V da LC 123/2006 com a redação da LC 214/2025 (Resolução CGSN nº 196/2026), válidos para 2027 e 2028.';

function snNumero($v, string $campo, float $min = 0, float $max = 1e12): float
{
    if ($v === null || $v === '') {
        return 0.0;
    }
    $i = decimalParaInt($v, 2);
    if ($i === null) {
        erro("Informe um valor válido em \"$campo\".");
    }
    $n = $i / 100;
    if ($n < $min || $n > $max) {
        erro("O valor de \"$campo\" está fora do intervalo aceito.");
    }
    return $n;
}

function snPct($v, string $campo, float $padrao, float $max = 100): float
{
    if ($v === null || $v === '') {
        return $padrao;
    }
    $i = decimalParaInt($v, 4);
    if ($i === null || $i < 0 || $i > $max * 10000) {
        erro("Informe um percentual válido em \"$campo\".");
    }
    return $i / 10000;
}

function r2(float $v): float
{
    return round($v + 0.0, 2);
}

/** Alíquota efetiva do DAS e partilha de CBS e IBS (em % da receita) para a faixa do RBT12. */
function snEnquadrar(string $anexo, float $rbt12): array
{
    $a = SN_ANEXOS[$anexo];
    $faixa = null;
    foreach ($a['faixas'] as $i => $f) {
        if ($rbt12 <= $f[0]) {
            $faixa = $i;
            break;
        }
    }
    if ($faixa === null) {
        erro('Receita bruta acima de R$ 4,8 milhões em 12 meses: a empresa sai do Simples Nacional.');
    }
    [, $nominal, $deduzir] = $a['faixas'][$faixa];
    $efetiva = $faixa === 0 ? $nominal : (($rbt12 * $nominal / 100) - $deduzir) / $rbt12 * 100;

    $cbsPct = $efetiva * $a['cbs'][$faixa] / 100;   // % da receita
    $ibsPct = $efetiva * $a['ibs'][$faixa] / 100;
    $localPct = $efetiva * $a['localPct'][$faixa] / 100;
    $teto = false;
    if ($faixa === 4 && isset($a['tetoIss']) && $efetiva > $a['tetoIss']['acima']) {
        $teto = true;
        $cbsPct = ($efetiva - 5) * $a['tetoIss']['cbs'] / 100;
        $ibsPct = ($efetiva - 5) * $a['tetoIss']['ibs'] / 100;
        $localPct = 5.0;
    }
    return [
        'faixa' => $faixa + 1,
        'nominal' => $nominal,
        'deduzir' => $deduzir,
        'efetiva' => $efetiva,
        'cbsPct' => $cbsPct,
        'ibsPct' => $ibsPct,
        'localPct' => $localPct,
        'tetoIss' => $teto,
        'sublimite' => $faixa === 5,
    ];
}

/**
 * Simples puro (CBS e IBS dentro do DAS) x Simples híbrido (CBS e IBS por fora, no regime regular).
 * Entradas mensais: receita, compras que dão crédito, % das vendas para empresas do regime regular.
 */
function acaoSimples(array $e): array
{
    $anexo = strtoupper((string)($e['anexo'] ?? 'I'));
    if (!isset(SN_ANEXOS[$anexo])) {
        erro('Escolha o anexo do Simples Nacional.');
    }
    $ano = (int)($e['ano'] ?? 2027);
    if ($ano < 2027 || $ano > 2028) {
        erro('A comparação do Simples usa as tabelas de 2027 e 2028.');
    }
    $rbt12 = snNumero($e['rbt12'] ?? null, 'faturamento dos últimos 12 meses', 0.01, 1e10);
    $receita = snNumero($e['receitaMes'] ?? null, 'faturamento do mês', 0.01, 1e10);
    $compras = snNumero($e['comprasCredito'] ?? null, 'compras que dão crédito', 0, 1e10);
    $b2b = snPct($e['percentualB2B'] ?? null, 'vendas para empresas', 0) / 100;
    $cbs = snPct($e['aliqCbs'] ?? null, 'CBS', 10.40, 30);
    $ibs = snPct($e['aliqIbs'] ?? null, 'IBS', 0.10, 30);
    $t = ($cbs + $ibs) / 100;

    $enq = snEnquadrar($anexo, $rbt12);
    $ae = $enq['efetiva'] / 100;
    $sDas = ($enq['cbsPct'] + $enq['ibsPct']) / max($enq['efetiva'], 1e-9); // fração do DAS que é CBS + IBS

    // ---- Simples puro: tudo no DAS
    $dasPuro = $receita * $ae;
    $cbsIbsNoDas = $receita * ($enq['cbsPct'] + $enq['ibsPct']) / 100;
    $vendasEmpresas = $receita * $b2b;
    $creditoClientePuro = $vendasEmpresas * ($enq['cbsPct'] + $enq['ibsPct']) / 100;
    $liquidoPuro = $receita - $dasPuro;

    // ---- Simples híbrido: DAS sem a fatia de CBS e IBS + CBS e IBS no regime regular, em dois jeitos de cobrar
    $hibrido = function (bool $repassar) use ($receita, $vendasEmpresas, $t, $ae, $sDas, $compras): array {
        if ($repassar) {
            // vendas para empresas: preço de hoje + CBS e IBS destacados; consumidor final: preço final igual
            $baseEmpresas = $vendasEmpresas;
            $recebido = $vendasEmpresas * (1 + $t) + ($receita - $vendasEmpresas);
        } else {
            // mesmo preço final para todos: a CBS e o IBS saem de dentro do preço
            $baseEmpresas = $vendasEmpresas / (1 + $t);
            $recebido = $receita;
        }
        $baseConsumidor = ($receita - $vendasEmpresas) / (1 + $t);
        $receitaSimples = $baseEmpresas + $baseConsumidor; // CBS e IBS por fora não entram na receita do Simples
        $das = $receitaSimples * $ae * (1 - $sDas);
        $debito = $receitaSimples * $t;
        $credito = $compras * $t;
        $aPagar = $debito - $credito;
        $liquido = $recebido - $das - $aPagar;
        $semCompras = $recebido - $das - $debito;
        $creditoCliente = $baseEmpresas * $t;
        return [
            'das' => $das, 'debito' => $debito, 'credito' => $credito, 'aPagar' => $aPagar,
            'recebido' => $recebido, 'liquido' => $liquido, 'semCompras' => $semCompras,
            'creditoCliente' => $creditoCliente,
            'custoCliente' => ($repassar ? $vendasEmpresas * (1 + $t) : $vendasEmpresas) - $creditoCliente,
        ];
    };
    $hRep = $hibrido(true);
    $hMan = $hibrido(false);
    $custoClientePuro = $vendasEmpresas - $creditoClientePuro;

    $fmtH = fn(array $h): array => [
        'das' => r2($h['das']),
        'debitoCbsIbs' => r2($h['debito']),
        'creditoCompras' => r2($h['credito']),
        'cbsIbsAPagar' => r2($h['aPagar']),
        'totalImpostos' => r2($h['das'] + $h['aPagar']),
        'recebido' => r2($h['recebido']),
        'liquido' => r2($h['liquido']),
        'diferencaMes' => r2($h['liquido'] - $liquidoPuro),
        'creditoCliente' => r2($h['creditoCliente']),
        'custoCliente' => r2($h['custoCliente']),
        'comprasEmpate' => $t > 0 ? r2(max(0, ($liquidoPuro - $h['semCompras']) / $t)) : null,
    ];

    $avisos = [];
    if ($enq['sublimite']) {
        $avisos[] = 'Faturamento acima de R$ 3,6 milhões (6ª faixa): o ' . SN_ANEXOS[$anexo]['local'] . ' e o IBS já ficam fora do DAS e seguem as regras normais. A comparação considera só a CBS.';
    }
    if ($enq['tetoIss']) {
        $avisos[] = 'Na 5ª faixa o ISS dentro do DAS fica limitado a 5%, e a diferença vai para os outros tributos, como prevê a tabela.';
    }
    if ($hRep['aPagar'] < 0 || $hMan['aPagar'] < 0) {
        $avisos[] = 'Os créditos das compras passaram do imposto das vendas neste mês. O saldo credor fica para os meses seguintes, conforme as regras do regime regular.';
    }
    if ($receita > $rbt12) {
        $avisos[] = 'O faturamento do mês está maior que o dos últimos 12 meses. Confira os valores.';
    }

    $dRep = $hRep['liquido'] - $liquidoPuro;
    $dMan = $hMan['liquido'] - $liquidoPuro;
    $brl = fn(float $v): string => 'R$ ' . number_format(abs($v), 2, ',', '.');
    $partes = [];
    if ($dRep <= 0.005 && $dMan <= 0.005) {
        $melhor = 'puro';
        $partes[] = 'Com esses números, ficar com a CBS e o IBS dentro do DAS (Simples puro) é o melhor para a empresa.';
        $partes[] = 'O híbrido só empata quando as compras com crédito chegam a ' . $brl((float)$fmtH($hMan)['comprasEmpate']) . ' por mês (mantendo o preço final).';
    } else {
        $melhor = 'hibrido';
        $partes[] = 'Com esses números, o híbrido pode deixar até ' . $brl(max($dRep, $dMan)) . ' a mais por mês na empresa.';
    }
    if ($vendasEmpresas > 0) {
        $dCli = $hRep['custoCliente'] - $custoClientePuro;
        $partes[] = 'Atenção ao cliente empresa: se você somar a CBS e o IBS ao preço, o custo líquido dele (já descontado o crédito) fica '
            . $brl($dCli) . ($dCli >= 0 ? ' maior' : ' menor') . ' do que comprando de você no Simples puro. Mantendo o preço final, ele economiza '
            . $brl($custoClientePuro - $hMan['custoCliente']) . ' por mês em crédito.';
    }
    $veredito = array_shift($partes);
    $detalhes = $partes;

    return [
        'anexo' => $anexo,
        'anexoNome' => SN_ANEXOS[$anexo]['nome'],
        'tributoLocal' => SN_ANEXOS[$anexo]['local'],
        'ano' => $ano,
        'enquadramento' => [
            'faixa' => $enq['faixa'],
            'aliquotaNominal' => $enq['nominal'],
            'valorDeduzir' => $enq['deduzir'],
            'aliquotaEfetiva' => round($enq['efetiva'], 4),
            'cbsIbsNoDasPct' => round($enq['cbsPct'] + $enq['ibsPct'], 4),
            'cbsNoDasPct' => round($enq['cbsPct'], 4),
            'ibsNoDasPct' => round($enq['ibsPct'], 4),
        ],
        'entradas' => [
            'rbt12' => r2($rbt12), 'receitaMes' => r2($receita), 'comprasCredito' => r2($compras),
            'percentualB2B' => round($b2b * 100, 2), 'aliqCbs' => $cbs, 'aliqIbs' => $ibs,
        ],
        'puro' => [
            'das' => r2($dasPuro),
            'cbsIbsDentroDoDas' => r2($cbsIbsNoDas),
            'totalImpostos' => r2($dasPuro),
            'liquido' => r2($liquidoPuro),
            'creditoCliente' => r2($creditoClientePuro),
            'custoCliente' => r2($custoClientePuro),
        ],
        'hibrido' => $fmtH($hRep),
        'hibridoMesmoPreco' => $fmtH($hMan),
        'melhor' => $melhor,
        'veredito' => $veredito,
        'detalhes' => $detalhes,
        'memoria' => [
            sprintf('Faixa %d do %s: alíquota nominal de %s%% e parcela a deduzir de R$ %s.', $enq['faixa'], SN_ANEXOS[$anexo]['nome'],
                number_format($enq['nominal'], 2, ',', '.'), number_format($enq['deduzir'], 2, ',', '.')),
            sprintf('Alíquota efetiva: (R$ %s × %s%% − R$ %s) ÷ R$ %s = %s%%.', number_format($rbt12, 2, ',', '.'),
                number_format($enq['nominal'], 2, ',', '.'), number_format($enq['deduzir'], 2, ',', '.'),
                number_format($rbt12, 2, ',', '.'), number_format($enq['efetiva'], 4, ',', '.')),
            sprintf('CBS e IBS dentro do DAS: %s%% da receita (CBS %s%% + IBS %s%%).',
                number_format($enq['cbsPct'] + $enq['ibsPct'], 4, ',', '.'), number_format($enq['cbsPct'], 4, ',', '.'), number_format($enq['ibsPct'], 4, ',', '.')),
            sprintf('Híbrido: DAS sem essa fatia + CBS e IBS de %s%% sobre a venda, menos o crédito das compras.', number_format($cbs + $ibs, 2, ',', '.')),
            'Híbrido somando ao preço: nas vendas para empresas a CBS e o IBS vão por fora, somados ao preço de hoje; para o consumidor final o preço final continua o mesmo.',
            'Híbrido com o mesmo preço: o preço final continua igual para todos, e a CBS e o IBS saem de dentro dele.',
            'No híbrido, a CBS e o IBS por fora não entram na receita do Simples. A faixa foi mantida pelo faturamento informado.',
        ],
        'avisos' => $avisos,
        'fonte' => SN_FONTE,
    ];
}

/**
 * Antes e depois para empresas do Lucro Presumido ou Real: PIS e Cofins de hoje x CBS e IBS.
 * O preço final é mantido; a CBS e o IBS são calculados por fora sobre o valor sem eles.
 */
function acaoComparativo(array $e): array
{
    $regime = ($e['regime'] ?? 'presumido') === 'real' ? 'real' : 'presumido';
    $receita = snNumero($e['receitaMes'] ?? null, 'faturamento do mês', 0.01, 1e10);
    $compras = snNumero($e['comprasCredito'] ?? null, 'compras que dão crédito', 0, 1e10);
    $cbs = snPct($e['aliqCbs'] ?? null, 'CBS', 10.40, 30);
    $ibs = snPct($e['aliqIbs'] ?? null, 'IBS', 0.10, 30);
    $t = ($cbs + $ibs) / 100;

    if ($regime === 'presumido') {
        $pis = $receita * 0.0065;
        $cofins = $receita * 0.03;
        $creditoHoje = 0.0;
        $explica = 'Lucro Presumido (cumulativo): PIS de 0,65% e Cofins de 3% sobre o faturamento, sem crédito das compras.';
    } else {
        $pis = $receita * 0.0165;
        $cofins = $receita * 0.076;
        $creditoHoje = $compras * 0.0925;
        $explica = 'Lucro Real (não cumulativo): PIS de 1,65% e Cofins de 7,6% sobre o faturamento, com crédito de 9,25% das compras.';
    }
    $hoje = $pis + $cofins - $creditoHoje;

    $base = $receita / (1 + $t);           // preço final mantido: a CBS e o IBS saem de dentro dele
    $debito = $base * $t;
    $creditoDepois = $compras * $t;
    $depois = $debito - $creditoDepois;
    $diferenca = $depois - $hoje;

    $avisos = ['O ICMS e o ISS continuam iguais em 2027 e 2028 e não entram nesta comparação.'];
    if ($depois < 0) {
        $avisos[] = 'Os créditos das compras passaram do imposto das vendas neste mês: sobra saldo credor de CBS e IBS.';
    }
    if ($regime === 'presumido') {
        $avisos[] = 'No Lucro Presumido a mudança é grande: hoje não há crédito de PIS e Cofins, e com a CBS passa a haver crédito de quase tudo o que a empresa compra para a atividade.';
    }
    return [
        'regime' => $regime,
        'explicacao' => $explica,
        'entradas' => ['receitaMes' => r2($receita), 'comprasCredito' => r2($compras), 'aliqCbs' => $cbs, 'aliqIbs' => $ibs],
        'hoje' => ['pis' => r2($pis), 'cofins' => r2($cofins), 'credito' => r2($creditoHoje), 'total' => r2($hoje),
            'cargaPct' => round($hoje / $receita * 100, 2)],
        'depois' => ['base' => r2($base), 'debito' => r2($debito), 'credito' => r2($creditoDepois), 'total' => r2($depois),
            'cargaPct' => round($depois / $receita * 100, 2)],
        'diferencaMes' => r2($diferenca),
        'diferencaAno' => r2($diferenca * 12),
        'veredito' => abs($diferenca) < 0.005
            ? 'Com esses números, o imposto sobre o consumo fica igual.'
            : ($diferenca > 0
                ? 'Com esses números, a empresa passa a pagar R$ ' . number_format($diferenca, 2, ',', '.') . ' a mais por mês com a CBS e o IBS.'
                : 'Com esses números, a empresa passa a pagar R$ ' . number_format(-$diferenca, 2, ',', '.') . ' a menos por mês com a CBS e o IBS.'),
        'comprasEmpate' => $t > 0 && $regime === 'presumido'
            ? r2(max(0, ($debito - $hoje) / $t))
            : ($t - 0.0925 != 0.0 ? r2(max(0, ($debito - ($pis + $cofins)) / ($t - 0.0925))) : null),
        'avisos' => $avisos,
    ];
}
