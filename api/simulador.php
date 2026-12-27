<?php
/**
 * Simulador da Reforma Tributária (CBS e IBS) — Tech Wolf
 *
 * Porte em PHP do cálculo da "Calculadora de Tributos" da Receita Federal,
 * regime regular, para operações simples (bens com NCM ou serviços com NBS).
 * Regras e tabelas: github.com/ReceitaFederal/calculadora-rtc-regime-regular
 * (licença MIT). A base em dados/rtc.sqlite é gerada por
 * tools/gerar_base.py a partir desse repositório.
 *
 * Ações:
 *   GET  ?acao=info
 *   GET  ?acao=buscar&tipo=ncm|nbs&q=texto
 *   GET  ?acao=opcoes&tipo=ncm|nbs&codigo=XXXXXXXX&ano=2027
 *   GET  ?acao=aliquotas&ano=2027
 *   POST ?acao=calcular  {tipo, codigo, cClassTrib, valor, ano, aliquotas:{cbs,ibsUf,ibsMun}}
 *   POST ?acao=lote      {ano, aliquotas, itens:[{tipo, codigo, cClassTrib?, valor, quantidade?, descricao?}]}
 *   POST ?acao=simples   Simples puro x híbrido (ver simples_nacional.php)
 *   POST ?acao=comparativo  PIS/Cofins de hoje x CBS e IBS (Lucro Presumido ou Real)
 *
 * Contas em inteiros (centavos e décimos de milésimo de ponto percentual),
 * arredondadas meio-para-par (HALF_EVEN), como na calculadora oficial:
 * alíquota publicada com 4 casas, base com 2 casas, tributo com 2 casas.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

const TRIBUTOS = [2 => 'cbs', 3 => 'ibsUf', 4 => 'ibsMun'];
const NOMES_TRIBUTO = ['cbs' => 'CBS', 'ibsUf' => 'IBS estadual', 'ibsMun' => 'IBS municipal'];
const ANO_ALIQUOTA_INFORMADA = 2027; // a partir daqui a alíquota é informada (como na API oficial)

// Alíquotas sugeridas a partir de 2027. CBS: Resolução do Senado nº 61/2026 fixou a
// referência em 10,5%; em 2027 e 2028 a CBS é cobrada com 0,1 ponto a menos (10,4%),
// e o IBS fica em 0,1% (0,05% estadual + 0,05% municipal). Editáveis na tela.
const SUGESTAO_2027 = ['cbs' => '10.40', 'ibsUf' => '0.05', 'ibsMun' => '0.05'];
// Acordo homologado no STF em 21/12/2026: a cobrança da CBS, do IBS e do Imposto Seletivo começa em 1º/3/2027.
// Até 28/2/2027 vale o regime de 31/12/2026.
const INICIO_COBRANCA = '2027-03-01';
const LOTE_MAX = 200;

define('SR_INTERNO', true);
require_once __DIR__ . '/simples_nacional.php';

final class ErroSimulador extends RuntimeException
{
    public function __construct(string $mensagem, public readonly int $status = 422)
    {
        parent::__construct($mensagem);
    }
}

function responder(array $dados, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function erro(string $mensagem, int $status = 422): never
{
    throw new ErroSimulador($mensagem, $status);
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $arquivo = getenv('RTC_DB') ?: __DIR__ . '/dados/rtc.sqlite';
        if (!is_file($arquivo)) {
            erro('Base de dados do simulador não encontrada.', 500);
        }
        $pdo = new PDO('sqlite:' . $arquivo, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
    return $pdo;
}

function q(string $sql, array $p = []): array
{
    $st = db()->prepare($sql);
    $st->execute($p);
    return $st->fetchAll();
}

function q1(string $sql, array $p = []): ?array
{
    $r = q($sql, $p);
    return $r[0] ?? null;
}

/* ---------- números ---------- */

/** "10,4" | "10.4" | 10.4 → inteiro na escala pedida (meio-para-par). */
function decimalParaInt($valor, int $casas): ?int
{
    if ($valor === null || $valor === '') {
        return null;
    }
    $s = str_replace([' ', 'R$'], '', (string)$valor);
    if (!str_contains($s, ',') && preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) {
        $s = str_replace('.', '', $s); // "1.000" = mil
    }
    if (str_contains($s, ',')) {
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    }
    if (!preg_match('/^-?\d+(\.\d+)?$/', $s)) {
        return null;
    }
    $neg = $s[0] === '-';
    $s = ltrim($s, '-');
    [$int, $frac] = array_pad(explode('.', $s, 2), 2, '');
    $frac = str_pad($frac, $casas + 1, '0');
    $principal = (int)($int . substr($frac, 0, $casas));
    $resto = substr($frac, $casas);
    // meio-para-par na casa seguinte
    $primeiro = (int)$resto[0];
    $demais = rtrim(substr($resto, 1), '0') !== '';
    if ($primeiro > 5 || ($primeiro === 5 && ($demais || $principal % 2 === 1))) {
        $principal++;
    }
    return $neg ? -$principal : $principal;
}

/** Divisão inteira com arredondamento meio-para-par (numerador e divisor positivos). */
function divPar(int $num, int $den): int
{
    $q = intdiv($num, $den);
    $r = $num - $q * $den;
    $dobro = 2 * $r;
    if ($dobro > $den || ($dobro === $den && $q % 2 === 1)) {
        $q++;
    }
    return $q;
}

function fmt(int $v, int $casas): string
{
    $neg = $v < 0;
    $v = abs($v);
    $s = str_pad((string)$v, $casas + 1, '0', STR_PAD_LEFT);
    $r = substr($s, 0, -$casas) . '.' . substr($s, -$casas);
    return ($neg ? '-' : '') . $r;
}

/** Alíquota (escala 1e-4 ponto percentual) para exibir com 2 a 4 casas. */
function fmtAliq(int $v): string
{
    $s = fmt($v, 4);
    $s = rtrim($s, '0');
    $casas = strlen(substr(strrchr($s, '.'), 1));
    if ($casas < 2) {
        $s .= str_repeat('0', 2 - $casas);
    }
    return $s;
}

/* ---------- regras ---------- */

function dataDoAno(int $ano): string
{
    $hoje = new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo'));
    $data = ((int)$hoje->format('Y') === $ano) ? $hoje->format('Y-m-d') : sprintf('%04d-01-01', $ano);
    if ($ano === 2027 && $data < INICIO_COBRANCA) {
        $data = INICIO_COBRANCA; // a cobrança começa em 1º/3/2027
    }
    return $data;
}

function vigente(string $prefixo, string $data): string
{
    return "{$prefixo}_INICIO_VIGENCIA <= :data AND COALESCE({$prefixo}_FIM_VIGENCIA, '9999-12-31') >= :data";
}

function validarAno($ano): int
{
    $ano = (int)$ano;
    if ($ano < 2026 || $ano > 2033) {
        erro('Ano fora do período da transição (2026 a 2033).');
    }
    return $ano;
}

function validarCodigo(string $tipo, string $codigo): string
{
    $codigo = preg_replace('/\D/', '', $codigo);
    $tam = $tipo === 'ncm' ? 8 : 9;
    if (strlen($codigo) !== $tam) {
        erro($tipo === 'ncm' ? 'Informe um NCM com 8 dígitos.' : 'Informe um NBS com 9 dígitos.');
    }
    return $codigo;
}

/** Documento fiscal da operação: NF-e para bens, NFS-e para serviços. */
function tipoDfe(string $tipo): int
{
    $sigla = $tipo === 'ncm' ? 'NF-e' : 'NFS-e';
    $r = q1('SELECT TPDF_ID FROM TIPO_DFE WHERE TPDF_SIGLA = ?', [$sigla]);
    return (int)($r['TPDF_ID'] ?? 0);
}

/** Tratamentos que o simulador calcula com segurança (sem ajuste, monofasia ou diferimento). */
function tratamentoSuportado(array $t): bool
{
    if ((int)$t['TRTR_IN_POSSUI_AJUSTE'] === 1 || (int)$t['TRTR_IN_POSSUI_MONOFASIA'] === 1) {
        return false;
    }
    if (trim((string)$t['TRTR_EXPRESSAO_PERCENTUAL_DIFERIMENTO']) !== '') {
        return false;
    }
    $aliq = trim((string)$t['TRTR_EXPRESSAO_ALIQUOTA']);
    $efet = str_replace(' ', '', (string)$t['TRTR_EXPRESSAO_ALIQUOTA_EFETIVA']);
    $calc = str_replace(' ', '', (string)$t['TRTR_EXPRESSAO_TRIBUTO_CALCULADO']);
    return in_array($aliq, ['aliquota', '0'], true)
        && $efet === 'aliquota*(1-percentualReducao)*(1-pRedutorCompraGov/100)'
        && $calc === 'baseCalculo*aliquotaEfetiva'
        && fatorBase((string)$t['TRTR_EXPRESSAO_BASE_CALCULO']) !== null;
}

/** Fator aplicado à base informada (sem Imposto Seletivo): 1, 0,5 ou 0. */
function fatorBase(string $expr): ?array
{
    $e = str_replace(' ', '', $expr);
    return match ($e) {
        'baseCalculoInformada', 'baseCalculoInformada-impostoSeletivoInformado+impostoSeletivoCalculado' => [1, 1],
        'baseCalculoInformada*0.5' => [1, 2],
        '(baseCalculoInformada-impostoSeletivoInformado+impostoSeletivoCalculado)*(1-100/100)' => [0, 1],
        default => null,
    };
}

/** A classificação vale para o NCM/NBS (anexo com prefixos e exceções, como na API oficial). */
function cobreNomenclatura(string $tipo, int $idClass, string $codigo, string $data): ?bool
{
    if ($tipo === 'ncm') {
        [$tab, $p, $col, $exc, $ep, $ecol, $fk] = ['NCM_APLICAVEL', 'NCMA', 'NCMA_NCM_CD', 'EXCECAO_NCM_APLICAVEL', 'ENCM', 'ENCM_NCM_CD', 'ENCM_NCMA_ID'];
    } else {
        [$tab, $p, $col, $exc, $ep, $ecol, $fk] = ['NBS_APLICAVEL', 'NBSA', 'NBSA_NBS_CD', 'EXCECAO_NBS_APLICAVEL', 'ENBS', 'ENBS_NBS_CD', 'ENBS_NBSA_ID'];
    }
    $temAnexo = q1("SELECT 1 FROM $tab WHERE {$p}_CLTR_ID = :id AND " . vigente($p, $data) . ' LIMIT 1',
        [':id' => $idClass, ':data' => $data]);
    if (!$temAnexo) {
        return null; // sem anexo: aceita qualquer código
    }
    $vinculos = q("SELECT {$p}_ID AS ID FROM $tab WHERE {$p}_CLTR_ID = :id AND :cod LIKE ($col || '%') AND " . vigente($p, $data),
        [':id' => $idClass, ':cod' => $codigo, ':data' => $data]);
    if (!$vinculos) {
        return false;
    }
    $temExcecaoTabela = (bool)q1("SELECT 1 FROM sqlite_master WHERE type='table' AND name = ?", [$exc]);
    $semExcecao = false;
    $algumaExcecao = false;
    foreach ($vinculos as $v) {
        $excecoes = $temExcecaoTabela ? q("SELECT $ecol AS C FROM $exc WHERE $fk = :v AND " . vigente($ep, $data),
            [':v' => $v['ID'], ':data' => $data]) : [];
        if (!$excecoes) {
            $semExcecao = true;
        }
        foreach ($excecoes as $e) {
            if (str_starts_with($codigo, (string)$e['C'])) {
                $algumaExcecao = true;
            }
        }
    }
    return !($algumaExcecao && !$semExcecao);
}

function classificacoesCandidatas(string $tipo, string $codigo, string $data): array
{
    $dfe = tipoDfe($tipo);
    $rows = q("SELECT ct.CLTR_ID, ct.CLTR_CD, ct.CLTR_DESCRICAO, ct.CLTR_TIPO_ALIQUOTA, ct.CLTR_NOMENCLATURA,
                      st.SITR_CD, st.SITR_DESCRICAO, tt.*
               FROM CLASSIFICACAO_TRIBUTARIA ct
               JOIN SITUACAO_TRIBUTARIA st ON st.SITR_ID = ct.CLTR_SITR_ID
               JOIN TRATAMENTO_CLASSIFICACAO tc ON tc.TRCL_CLTR_ID = ct.CLTR_ID AND " . vigente('TRCL', $data) . "
               JOIN TRATAMENTO_TRIBUTARIO tt ON tt.TRTR_ID = tc.TRCL_TRTR_ID
               WHERE " . vigente('CLTR', $data) . "
                 AND ct.CLTR_TIPO_ALIQUOTA IN ('Padrão', 'Uniforme nacional (referência)', 'Sem alíquota')
                 AND EXISTS (SELECT 1 FROM TIPO_DFE_CLASSIFICACAO d WHERE d.TDCL_CLTR_ID = ct.CLTR_ID
                             AND d.TDCL_TPDF_ID = :dfe AND " . vigente('TDCL', $data) . ")
               ORDER BY ct.CLTR_CD", [':data' => $data, ':dfe' => $dfe]);
    $saida = [];
    foreach ($rows as $r) {
        if (!tratamentoSuportado($r)) {
            continue;
        }
        $cobre = cobreNomenclatura($tipo, (int)$r['CLTR_ID'], $codigo, $data);
        if ($cobre === false) {
            continue;
        }
        $nom = (string)$r['CLTR_NOMENCLATURA'];
        if ($cobre === null && !str_contains($nom, strtoupper($tipo))) {
            continue; // situação sem anexo que não usa este tipo de código
        }
        // geral: regra geral; produto: benefício cujo anexo cita este código;
        // outras: situações especiais que dependem de condição da operação
        $r['GRUPO'] = $r['CLTR_CD'] === '000001' ? 'geral' : ($cobre === true ? 'produto' : 'outras');
        $saida[] = $r;
    }
    return $saida;
}

function reducoes(int $idClass, string $data): array
{
    $out = ['cbs' => 0, 'ibsUf' => 0, 'ibsMun' => 0];
    foreach (TRIBUTOS as $id => $chave) {
        $r = q1('SELECT PERE_VALOR FROM PERCENTUAL_REDUCAO WHERE PERE_CLTR_ID = :c AND PERE_TBTO_ID = :t AND ' . vigente('PERE', $data)
            . ' ORDER BY PERE_INICIO_VIGENCIA DESC LIMIT 1', [':c' => $idClass, ':t' => $id, ':data' => $data]);
        $out[$chave] = $r ? (int)decimalParaInt($r['PERE_VALOR'], 4) : 0; // escala 1e-4 %
    }
    return $out;
}

function fundamentacao(int $idClass, string $data): ?string
{
    $r = q1('SELECT fl.FDLG_TEXTO_CURTO AS curto FROM FUNDAMENTACAO_CLASSIFICACAO fc
             JOIN FUNDAMENTACAO_LEGAL fl ON fl.FDLG_ID = fc.FDCL_FDLG_ID
             WHERE fc.FDCL_CLTR_ID = :c AND ' . vigente('FDCL', $data) . ' LIMIT 1', [':c' => $idClass, ':data' => $data]);
    return $r['curto'] ?? null;
}

function aliquotasPadrao(int $ano, string $data): array
{
    if ($ano >= ANO_ALIQUOTA_INFORMADA) {
        return ['valores' => SUGESTAO_2027, 'editavel' => true,
            'origem' => 'CBS de 10,4% (referência de 10,5% fixada pela Resolução do Senado nº 61/2026, menos 0,1 ponto na transição) e IBS de 0,1%, cobrados a partir de 1º de março de 2027. Para os anos seguintes, ajuste conforme as alíquotas publicadas.'];
    }
    $out = [];
    foreach (TRIBUTOS as $id => $chave) {
        $r = q1('SELECT ALRE_VALOR FROM ALIQUOTA_REFERENCIA WHERE ALRE_TBTO_ID = :t AND ' . vigente('ALRE', $data),
            [':t' => $id, ':data' => $data]);
        $out[$chave] = $r ? fmtAliq((int)decimalParaInt($r['ALRE_VALOR'], 4)) : '0.00';
    }
    return ['valores' => $out, 'editavel' => false,
        'origem' => 'Alíquotas de referência de 2026 (ano de teste) da base oficial da calculadora.'];
}

/* ---------- ações ---------- */

function acaoInfo(): never
{
    $meta = [];
    foreach (q('SELECT CHAVE, VALOR FROM META') as $m) {
        $meta[$m['CHAVE']] = $m['VALOR'];
    }
    responder(['base' => $meta, 'anos' => range(2026, 2033)]);
}

function acaoBuscar(): never
{
    $tipo = ($_GET['tipo'] ?? 'ncm') === 'nbs' ? 'nbs' : 'ncm';
    $texto = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($texto) < 2) {
        responder(['itens' => []]);
    }
    $norm = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower($texto)) ?: mb_strtolower($texto);
    $norm = preg_replace('/[^a-z0-9]+/', ' ', $norm);
    $digitos = preg_replace('/\D/', '', $texto);
    $params = [':tipo' => $tipo];
    $cond = [];
    if ($digitos !== '' && strlen($digitos) >= 2 && ctype_digit(str_replace(['.', ' ', '-'], '', $texto))) {
        $cond[] = 'CODIGO LIKE :cod';
        $params[':cod'] = $digitos . '%';
    } else {
        $i = 0;
        foreach (array_slice(array_filter(explode(' ', $norm), fn($p) => strlen($p) >= 2), 0, 5) as $palavra) {
            // Casa só no começo de palavra ("vestido" não acha "revestidos") e aceita plural ("camisetas").
            if (strlen($palavra) > 4 && str_ends_with($palavra, 's')) {
                $palavra = substr($palavra, 0, -1);
            }
            $cond[] = "(' ' || replace(replace(replace(BUSCA, '(', ' '), ',', ' '), '.', ' ')) LIKE :p$i";
            $params[":p$i"] = '% ' . $palavra . '%';
            $i++;
        }
    }
    if (!$cond) {
        responder(['itens' => []]);
    }
    $rows = q('SELECT CODIGO, DESCRICAO, CAMINHO FROM ITEM_BUSCA WHERE TIPO = :tipo AND ' . implode(' AND ', $cond)
        . ' ORDER BY length(CAMINHO), CODIGO LIMIT 30', $params);
    responder(['itens' => array_map(fn($r) => [
        'codigo' => $r['CODIGO'], 'descricao' => $r['DESCRICAO'], 'caminho' => $r['CAMINHO'],
    ], $rows)]);
}

function acaoOpcoes(): never
{
    $tipo = ($_GET['tipo'] ?? 'ncm') === 'nbs' ? 'nbs' : 'ncm';
    $codigo = validarCodigo($tipo, (string)($_GET['codigo'] ?? ''));
    $ano = validarAno($_GET['ano'] ?? 2027);
    $data = dataDoAno($ano);
    $item = q1('SELECT DESCRICAO, CAMINHO FROM ITEM_BUSCA WHERE TIPO = ? AND CODIGO = ?', [$tipo, $codigo]);
    if (!$item) {
        erro(($tipo === 'ncm' ? 'NCM' : 'NBS') . ' não encontrado na tabela oficial.', 404);
    }
    $opcoes = [];
    foreach (classificacoesCandidatas($tipo, $codigo, $data) as $c) {
        $red = reducoes((int)$c['CLTR_ID'], $data);
        $opcoes[] = [
            'cClassTrib' => $c['CLTR_CD'],
            'cst' => $c['SITR_CD'],
            'descricao' => $c['CLTR_DESCRICAO'],
            'situacao' => $c['SITR_DESCRICAO'],
            'reducao' => ['cbs' => fmtAliq($red['cbs']), 'ibsUf' => fmtAliq($red['ibsUf']), 'ibsMun' => fmtAliq($red['ibsMun'])],
            'fundamentacao' => fundamentacao((int)$c['CLTR_ID'], $data),
            'grupo' => $c['GRUPO'],
        ];
    }
    // Produtos sujeitos ao Imposto Seletivo (fora do escopo deste simulador)
    $seletivo = false;
    if ($tipo === 'ncm' && $ano >= 2027) {
        $seletivo = (bool)q1("SELECT 1 FROM NCM_APLICAVEL na JOIN CLASSIFICACAO_TRIBUTARIA ct ON ct.CLTR_ID = na.NCMA_CLTR_ID
            WHERE ct.CLTR_TIPO_ALIQUOTA = 'Alíquotas Combinadas (Ad Valorem e Ad Rem)'
            AND :cod LIKE (na.NCMA_NCM_CD || '%') AND " . vigente('NCMA', $data) . ' LIMIT 1', [':cod' => $codigo, ':data' => $data]);
    }
    responder([
        'item' => ['tipo' => $tipo, 'codigo' => $codigo, 'descricao' => $item['DESCRICAO'], 'caminho' => $item['CAMINHO']],
        'ano' => $ano,
        'opcoes' => $opcoes,
        'aliquotas' => aliquotasPadrao($ano, $data),
        'impostoSeletivo' => $seletivo,
    ]);
}

function calcular(array $e): array
{
    $tipo = ($e['tipo'] ?? 'ncm') === 'nbs' ? 'nbs' : 'ncm';
    $codigo = validarCodigo($tipo, (string)($e['codigo'] ?? ''));
    $ano = validarAno($e['ano'] ?? 2027);
    $data = dataDoAno($ano);
    $cClass = preg_replace('/\D/', '', (string)($e['cClassTrib'] ?? '000001'));
    $base = decimalParaInt($e['valor'] ?? null, 2);
    if ($base === null || $base <= 0 || $base > 99999999999) {
        erro('Informe um valor de venda válido.');
    }

    $escolhida = null;
    foreach (classificacoesCandidatas($tipo, $codigo, $data) as $c) {
        if ($c['CLTR_CD'] === $cClass) {
            $escolhida = $c;
            break;
        }
    }
    if (!$escolhida) {
        erro("A classificação $cClass não se aplica a este " . strtoupper($tipo) . ' na data do cálculo.');
    }

    $padrao = aliquotasPadrao($ano, $data);
    $informadas = $padrao['valores'];
    if ($padrao['editavel'] && isset($e['aliquotas']) && is_array($e['aliquotas'])) {
        foreach (TRIBUTOS as $chave) {
            if (isset($e['aliquotas'][$chave]) && $e['aliquotas'][$chave] !== '') {
                $informadas[$chave] = (string)$e['aliquotas'][$chave];
            }
        }
    }

    $red = reducoes((int)$escolhida['CLTR_ID'], $data);
    [$fn, $fd] = fatorBase((string)$escolhida['TRTR_EXPRESSAO_BASE_CALCULO']);
    $baseCalc = divPar($base * $fn, $fd);           // centavos, 2 casas
    $exprAliq = trim((string)$escolhida['TRTR_EXPRESSAO_ALIQUOTA']);
    $semAliquota = $escolhida['CLTR_TIPO_ALIQUOTA'] === 'Sem alíquota';

    $tributos = [];
    $totalTributo = 0;
    foreach (TRIBUTOS as $chave) {
        $aliq = decimalParaInt($informadas[$chave], 4);
        if ($aliq === null || $aliq < 0 || $aliq > 1000000) {
            erro('Alíquota inválida para ' . NOMES_TRIBUTO[$chave] . '.');
        }
        // Como na API oficial: com alíquota informada, ela prevalece sobre a expressão fixa "0";
        // sem alíquota informada (2026), a expressão "0" zera a alíquota.
        if (!$padrao['editavel'] && $exprAliq === '0') {
            $aliq = 0;
        }
        if ($semAliquota && !$padrao['editavel']) {
            $aliq = 0;
        }
        $r = $red[$chave];                                    // escala 1e-4 %
        $efetiva = divPar($aliq * (1000000 - $r), 1000000);   // alíquota efetiva publicada (4 casas)
        $valor = divPar($baseCalc * $efetiva, 1000000);       // centavos
        $totalTributo += $valor;
        $tributos[$chave] = [
            'nome' => NOMES_TRIBUTO[$chave],
            'aliquota' => fmtAliq($aliq),
            'reducao' => fmtAliq($r),
            'aliquotaEfetiva' => fmtAliq($efetiva),
            'valor' => fmt($valor, 2),
        ];
    }
    $efetivaTotal = $base > 0 ? divPar($totalTributo * 10000, $base) : 0; // 0,01 % sobre o valor da venda

    $memoria = [];
    if ($fn !== 1 || $fd !== 1) {
        $memoria[] = sprintf('Base de cálculo: R$ %s × %s = R$ %s', fmt($base, 2), $fn === 0 ? '0' : '50%', fmt($baseCalc, 2));
    } else {
        $memoria[] = sprintf('Base de cálculo: R$ %s', fmt($baseCalc, 2));
    }
    foreach ($tributos as $t) {
        $memoria[] = $t['reducao'] !== '0.00'
            ? sprintf('%s: %s%% × (1 − %s%%) = %s%% → R$ %s × %s%% = R$ %s', $t['nome'], $t['aliquota'], $t['reducao'], $t['aliquotaEfetiva'], fmt($baseCalc, 2), $t['aliquotaEfetiva'], $t['valor'])
            : sprintf('%s: R$ %s × %s%% = R$ %s', $t['nome'], fmt($baseCalc, 2), $t['aliquotaEfetiva'], $t['valor']);
    }

    return [
        'item' => ['tipo' => $tipo, 'codigo' => $codigo],
        'ano' => $ano,
        'dataCalculo' => $data,
        'classificacao' => [
            'cst' => $escolhida['SITR_CD'], 'cClassTrib' => $escolhida['CLTR_CD'],
            'descricao' => $escolhida['CLTR_DESCRICAO'],
            'fundamentacao' => fundamentacao((int)$escolhida['CLTR_ID'], $data),
        ],
        'valorVenda' => fmt($base, 2),
        'baseCalculo' => fmt($baseCalc, 2),
        'tributos' => $tributos,
        'ibs' => fmt((int)decimalParaInt($tributos['ibsUf']['valor'], 2) + (int)decimalParaInt($tributos['ibsMun']['valor'], 2), 2),
        'total' => fmt($totalTributo, 2),
        'cargaEfetiva' => fmt($efetivaTotal, 2),
        'aliquotasOrigem' => $padrao['origem'],
        'memoria' => $memoria,
        'simulacao' => $padrao['editavel'],
    ];
}

/** Vários itens de uma vez: cada linha é calculada como no cálculo individual. */
function acaoLote(array $e): array
{
    $itens = $e['itens'] ?? null;
    if (!is_array($itens) || !$itens) {
        erro('Inclua pelo menos um item.');
    }
    if (count($itens) > LOTE_MAX) {
        erro('Envie no máximo ' . LOTE_MAX . ' itens por vez.');
    }
    $ano = validarAno($e['ano'] ?? 2027);
    $data = dataDoAno($ano);
    $linhas = [];
    $totais = ['valor' => 0, 'cbs' => 0, 'ibs' => 0, 'total' => 0];
    $ok = 0;
    foreach (array_values($itens) as $i => $it) {
        if (!is_array($it)) {
            $linhas[] = ['linha' => $i + 1, 'erro' => 'Linha inválida.'];
            continue;
        }
        try {
            $tipo = ($it['tipo'] ?? 'ncm') === 'nbs' ? 'nbs' : 'ncm';
            $codigo = validarCodigo($tipo, (string)($it['codigo'] ?? ''));
            $qtd = decimalParaInt($it['quantidade'] ?? '1', 3);
            if ($qtd === null || $qtd <= 0 || $qtd > 100000000) {
                erro('Quantidade inválida.');
            }
            $unit = decimalParaInt($it['valor'] ?? null, 2);
            if ($unit === null || $unit <= 0) {
                erro('Valor inválido.');
            }
            $valorTotal = divPar($unit * $qtd, 1000); // centavos
            $cands = classificacoesCandidatas($tipo, $codigo, $data);
            $beneficios = count(array_filter($cands, fn($c) => $c['GRUPO'] === 'produto'));
            $cClass = preg_replace('/\D/', '', (string)($it['cClassTrib'] ?? ''));
            if ($cClass === '') {
                $geral = array_values(array_filter($cands, fn($c) => $c['GRUPO'] === 'geral'));
                $cClass = ($geral[0] ?? $cands[0] ?? null)['CLTR_CD'] ?? '000001';
            }
            $r = calcular([
                'tipo' => $tipo, 'codigo' => $codigo, 'cClassTrib' => $cClass, 'ano' => $ano,
                'valor' => fmt($valorTotal, 2), 'aliquotas' => $e['aliquotas'] ?? null,
            ]);
            $nome = q1('SELECT DESCRICAO, CAMINHO FROM ITEM_BUSCA WHERE TIPO = ? AND CODIGO = ?', [$tipo, $codigo]);
            $cbsC = decimalParaInt($r['tributos']['cbs']['valor'], 2);
            $ibsC = decimalParaInt($r['tributos']['ibsUf']['valor'], 2) + decimalParaInt($r['tributos']['ibsMun']['valor'], 2);
            $linhas[] = [
                'linha' => $i + 1,
                'descricao' => mb_substr(trim((string)($it['descricao'] ?? '')), 0, 120) ?: ($nome['DESCRICAO'] ?? ''),
                'tipo' => $tipo,
                'codigo' => $codigo,
                'cClassTrib' => $r['classificacao']['cClassTrib'],
                'situacao' => $r['classificacao']['descricao'],
                'quantidade' => fmt($qtd, 3),
                'valor' => fmt($valorTotal, 2),
                'cbs' => fmt($cbsC, 2),
                'ibs' => fmt($ibsC, 2),
                'total' => $r['total'],
                'carga' => $r['cargaEfetiva'],
                'beneficios' => $beneficios,
            ];
            $totais['valor'] += $valorTotal;
            $totais['cbs'] += $cbsC;
            $totais['ibs'] += $ibsC;
            $totais['total'] += $cbsC + $ibsC;
            $ok++;
        } catch (ErroSimulador $x) {
            $linhas[] = ['linha' => $i + 1, 'codigo' => (string)($it['codigo'] ?? ''), 'erro' => $x->getMessage()];
        }
    }
    return [
        'ano' => $ano,
        'linhas' => $linhas,
        'calculados' => $ok,
        'totais' => [
            'valor' => fmt($totais['valor'], 2), 'cbs' => fmt($totais['cbs'], 2), 'ibs' => fmt($totais['ibs'], 2),
            'total' => fmt($totais['total'], 2),
            'carga' => $totais['valor'] > 0 ? fmt(divPar($totais['total'] * 10000, $totais['valor']), 2) : '0.00',
        ],
    ];
}

/* ---------- roteamento ---------- */

if (defined('SR_SEM_ROTA')) {
    return; // incluído como biblioteca (testes, outros sistemas)
}

try {
    $acao = $_GET['acao'] ?? 'info';
    $acoesPost = ['calcular' => 'calcular', 'lote' => 'acaoLote', 'simples' => 'acaoSimples', 'comparativo' => 'acaoComparativo'];
    if (isset($acoesPost[$acao])) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            erro('Use POST.', 405);
        }
        $bruto = (string)file_get_contents('php://input', false, null, 0, 200000);
        $entrada = json_decode($bruto, true);
        if (!is_array($entrada)) {
            erro('Corpo JSON inválido.', 400);
        }
        responder(($acoesPost[$acao])($entrada));
    }
    match ($acao) {
        'info' => acaoInfo(),
        'buscar' => acaoBuscar(),
        'opcoes' => acaoOpcoes(),
        'aliquotas' => (function (): never {
            $ano = validarAno($_GET['ano'] ?? 2027);
            responder(aliquotasPadrao($ano, dataDoAno($ano)));
        })(),
        default => erro('Ação desconhecida.', 404),
    };
} catch (ErroSimulador $x) {
    responder(['erro' => $x->getMessage()], $x->status);
} catch (Throwable $t) {
    error_log('[simulador-reforma] ' . $t->getMessage());
    responder(['erro' => 'Não foi possível calcular agora. Tente de novo em instantes.'], 500);
}
