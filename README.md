# Simulador da Reforma Tributária: CBS, IBS e Simples Nacional

Motor de cálculo em PHP para a reforma tributária brasileira (EC 132/2023 e LC 214/2025). Calcula a **CBS** e o **IBS** de produtos e serviços, compara o **Simples Nacional puro com o Simples híbrido** e mostra quanto uma empresa do **Lucro Presumido ou Real** passa a pagar em relação ao PIS e à Cofins de hoje.

É o motor do simulador gratuito que está no ar em **[techwolf.com.br/simulador-reforma-tributaria.html](https://techwolf.com.br/simulador-reforma-tributaria.html)**.

## Por que este motor

- **Roda sozinho em PHP.** Não precisa do servidor Java da Receita nem de API externa paga: basta PHP com SQLite. Funciona em hospedagem compartilhada comum, onde estão muitas lojas virtuais e sistemas pequenos.
- **Item a item, pelo NCM ou NBS.** Cada produto recebe a classificação tributária e as reduções certas, e uma lista inteira pode ser calculada de uma vez.
- **Planejamento, não só apuração.** A [calculadora oficial do Simples Nacional](https://github.com/ReceitaFederal/calculadora-rtc-simples-nacional) calcula o imposto de cada nota com as alíquotas que o PGDAS já apurou para a empresa. Ela não compara regimes. Este motor responde à pergunta anterior: vale mais ficar no Simples puro, ir para o híbrido ou como fica o Lucro Presumido?

## O que ele calcula

| Ação | O que faz |
|---|---|
| `calcular` | CBS e IBS de um produto (NCM) ou serviço (NBS), com as reduções da lei (cesta básica zerada, reduções de 60% e de 30%) e a memória de cálculo |
| `lote` | Uma lista de até 200 itens de uma vez, com total, carga efetiva e erro tratado linha a linha |
| `simples` | Simples puro (CBS e IBS dentro do DAS) contra o Simples híbrido (CBS e IBS por fora, com crédito), somando ao preço ou mantendo o preço final, com o efeito no crédito do cliente empresa |
| `comparativo` | PIS e Cofins de hoje contra CBS e IBS, no Lucro Presumido ou no Lucro Real |
| `buscar` | Busca de NCM e NBS pelo nome do produto ou serviço |

## Regras implementadas

- **Base oficial.** As classificações tributárias (cClassTrib), as reduções e as listas de NCM e NBS vêm da [calculadora oficial da Receita Federal](https://github.com/ReceitaFederal/calculadora-rtc-regime-regular), licença MIT. O script `tools/gerar_base.py` aplica as migrações oficiais e gera a base em SQLite, sem precisar de Java.
- **Arredondamento igual ao oficial.** As contas são feitas em inteiros, com arredondamento meio-para-par (HALF_EVEN): alíquota com 4 casas, base e tributo com 2.
- **Alíquotas de 2027:** CBS de 10,4% (referência de 10,5% da Resolução do Senado nº 61/2026, menos 0,1 ponto na transição) e IBS de 0,1%. Todas podem ser informadas na requisição.
- **Início da cobrança em 1º/3/2027**, conforme o acordo homologado no STF em 21/12/2026. Em janeiro e fevereiro vale o regime de 2026.
- **Simples Nacional 2027 e 2028:** Anexos I a V com as faixas e a partilha da Resolução CGSN nº 196/2026, inclusive o teto de 5% do ISS nos Anexos III e IV.
- **Cálculo "por fora":** a CBS e o IBS não entram na própria base. O motor mostra os dois cenários: somando ao preço e mantendo o preço final.

## Como usar

Requisitos: PHP 8.1 ou mais novo com a extensão `pdo_sqlite`, e Python 3.8+ só para gerar a base.

```bash
# 1. Baixe o repositório oficial da Receita (zip ou git clone) e gere a base
python tools/gerar_base.py calculadora-rtc-regime-regular-main.zip

# 2. Suba um servidor local
php -S localhost:8000 -t api

# 3. Teste
curl "localhost:8000/simulador.php?acao=buscar&tipo=ncm&q=camiseta"
```

Exemplos de requisição para todas as ações estão em [`exemplos/requisicoes.http`](exemplos/requisicoes.http).

### Exemplo: Simples puro ou híbrido?

```bash
curl -X POST "localhost:8000/simulador.php?acao=simples" \
  -H "Content-Type: application/json" \
  -d '{"anexo":"I","rbt12":"600000","receitaMes":"50000","comprasCredito":"20000","percentualB2B":"30"}'
```

Para esse comércio (Anexo I, R$ 600 mil nos últimos 12 meses), o DAS do Simples puro é de **R$ 3.595,00** por mês. No híbrido mantendo o preço, o total vai a **R$ 5.400,25**, e ele só empataria com cerca de R$ 37 mil de compras com crédito por mês. A resposta traz o veredito, os detalhes e a memória de cálculo.

### Usar dentro de outro sistema PHP

```php
define('SR_SEM_ROTA', true);           // carrega só as funções, sem responder HTTP
require 'api/simulador.php';

$r = calcular(['tipo' => 'ncm', 'codigo' => '61091000', 'cClassTrib' => '000001', 'valor' => '100', 'ano' => 2027]);
echo $r['total'];                       // 10.50
```

## Testes

```bash
php tests/run.php
```

Os testes conferem os exemplos de produto, de lote, do Simples e do Lucro Presumido. Os de produto e de lote precisam da base e são pulados quando ela não existe.

## Estrutura

```
api/simulador.php         rotas, busca e cálculo de CBS e IBS por item e em lote
api/simples_nacional.php  Simples puro x híbrido e comparativo com o PIS e a Cofins
api/dados/                base gerada (fora do Git) e .htaccess que bloqueia o acesso direto
tools/gerar_base.py       gera api/dados/rtc.sqlite a partir da base oficial da Receita
tests/run.php             testes sem dependências
```

## Aviso

Este projeto é uma simulação para planejamento e **não substitui a orientação de um contador**. As alíquotas de 2029 em diante ainda não foram publicadas e precisam ser informadas. A regulamentação continua mudando, então confira sempre a legislação mais recente.

## Licença e créditos

Código sob a licença MIT (veja [LICENSE](LICENSE)). As regras e a base de dados derivam da [calculadora da Receita Federal](https://github.com/ReceitaFederal/calculadora-rtc-regime-regular), também MIT.

Feito por **[Kaic Cardoso](https://github.com/Kaic-cardoso)**, fundador da [Tech Wolf](https://techwolf.com.br). Precisa integrar esse cálculo ao seu ERP, loja virtual ou emissor de nota? [Fale com a Tech Wolf](https://techwolf.com.br/contato.html).
