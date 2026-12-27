<?php
/**
 * Testes do motor de cálculo. Sem dependências: rode com
 *   php tests/run.php
 *
 * Os testes de produto e de lote precisam da base (api/dados/rtc.sqlite,
 * gerada por tools/gerar_base.py) e são pulados quando ela não existe.
 * Para usar uma base em outro lugar: RTC_DB=/caminho/rtc.sqlite php tests/run.php
 */

declare(strict_types=1);

define('SR_SEM_ROTA', true);
require __DIR__ . '/../api/simulador.php';

$ok = 0;
$falhas = 0;
$pulados = 0;

function confere(string $nome, $obtido, $esperado): void
{
    global $ok, $falhas;
    if ($obtido == $esperado) {
        $ok++;
        echo "  ok    $nome\n";
    } else {
        $falhas++;
        echo "  FALHA $nome\n        esperado: " . var_export($esperado, true) . "\n        obtido:   " . var_export($obtido, true) . "\n";
    }
}

function falhaCom(string $nome, callable $f, string $trecho): void
{
    global $ok, $falhas;
    try {
        $f();
        $falhas++;
        echo "  FALHA $nome (não deu erro)\n";
    } catch (ErroSimulador $e) {
        if (str_contains($e->getMessage(), $trecho)) {
            $ok++;
            echo "  ok    $nome\n";
        } else {
            $falhas++;
            echo "  FALHA $nome\n        mensagem: {$e->getMessage()}\n";
        }
    }
}

echo "Simples Nacional (2027)\n";
// Comércio, Anexo I, R$ 600 mil nos últimos 12 meses, R$ 50 mil no mês,
// R$ 20 mil de compras com crédito e 30% das vendas para empresas.
$sn = acaoSimples([
    'anexo' => 'I', 'rbt12' => '600000', 'receitaMes' => '50000',
    'comprasCredito' => '20000', 'percentualB2B' => '30',
]);
confere('DAS do Simples puro', $sn['puro']['das'], 3595);
confere('CBS e IBS dentro do DAS', $sn['puro']['cbsIbsDentroDoDas'], 557.23);
confere('Híbrido mantendo o preço: DAS', $sn['hibridoMesmoPreco']['das'], 2749.12);
confere('Híbrido mantendo o preço: CBS e IBS a pagar', $sn['hibridoMesmoPreco']['cbsIbsAPagar'], 2651.13);
confere('Híbrido mantendo o preço: total', $sn['hibridoMesmoPreco']['totalImpostos'], 5400.25);
confere('Compras para empatar', $sn['hibridoMesmoPreco']['comprasEmpate'], 37192.85);
confere('Veredito aponta o Simples puro', str_contains($sn['veredito'], 'Simples puro'), true);
falhaCom('Anexo inexistente', fn() => acaoSimples(['anexo' => 'IX', 'rbt12' => '1', 'receitaMes' => '1']), 'nexo');

echo "Antes e depois (Lucro Presumido)\n";
$cp = acaoComparativo(['regime' => 'presumido', 'receitaMes' => '100000', 'comprasCredito' => '40000']);
confere('PIS e Cofins de hoje', $cp['hoje']['total'], 3650);
confere('Base mantendo o preço final', $cp['depois']['base'], 90497.74);
confere('CBS e IBS sobre as vendas', $cp['depois']['debito'], 9502.26);
confere('Crédito das compras', $cp['depois']['credito'], 4200);
confere('CBS e IBS a pagar', $cp['depois']['total'], 5302.26);
confere('Diferença por mês', $cp['diferencaMes'], 1652.26);

$base = getenv('RTC_DB') ?: __DIR__ . '/../api/dados/rtc.sqlite';
if (!is_file($base)) {
    $pulados = 6;
    echo "Produto e lote: pulados (base não encontrada; gere com tools/gerar_base.py)\n";
} else {
    echo "Produto (NCM) e lote\n";
    $c = calcular(['tipo' => 'ncm', 'codigo' => '61091000', 'cClassTrib' => '000001', 'valor' => '100', 'ano' => 2027]);
    confere('Camiseta de R$ 100: CBS + IBS', $c['total'], '10.50');
    confere('Cobrança começa em 1º/3/2027', $c['dataCalculo'], '2027-03-01');
    $c26 = calcular(['tipo' => 'ncm', 'codigo' => '61091000', 'cClassTrib' => '000001', 'valor' => '100', 'ano' => 2026]);
    confere('2026, ano de teste: 1%', $c26['total'], '1.00');
    $arroz = calcular(['tipo' => 'ncm', 'codigo' => '10063021', 'cClassTrib' => '200003', 'valor' => '100', 'ano' => 2027]);
    confere('Arroz da cesta básica: alíquota zero', $arroz['total'], '0.00');
    $lote = acaoLote(['ano' => 2027, 'itens' => [
        ['tipo' => 'ncm', 'codigo' => '61091000', 'valor' => '59,90', 'quantidade' => '10'],
        ['tipo' => 'nbs', 'codigo' => '126021000', 'valor' => '50'],
    ]]);
    confere('Lote: valor total', $lote['totais']['valor'], '649.00');
    confere('Lote: CBS + IBS', $lote['totais']['total'], '68.14');
}

echo "\n$ok ok, $falhas falha(s)" . ($pulados ? ", $pulados pulado(s)" : '') . "\n";
exit($falhas ? 1 : 0);
