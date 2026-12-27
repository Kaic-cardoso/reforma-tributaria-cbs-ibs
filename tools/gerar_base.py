#!/usr/bin/env python3
"""
Gera a base do Simulador da Reforma Tributária (api/dados/rtc.sqlite)
a partir do repositório oficial da Receita Federal (licença MIT):
  https://github.com/ReceitaFederal/calculadora-rtc-regime-regular

Uso:
  python gerar_base.py <pasta-ou-zip-do-repositorio> [saida.sqlite]

Não precisa de Java nem de Maven: aplica os scripts SQL do Flyway (flyway/sql)
na ordem oficial (beforeMigrate, B0001, V0002..Vn, afterMigrate) num SQLite
temporário e copia só o que o simulador usa.
"""
import os, re, sys, glob, html, sqlite3, tempfile, zipfile, shutil, datetime

def localizar_repo(origem):
    if zipfile.is_zipfile(origem):
        tmp = tempfile.mkdtemp()
        zipfile.ZipFile(origem).extractall(tmp)
        origem = tmp
    for raiz, dirs, _ in os.walk(origem):
        if os.path.isdir(os.path.join(raiz, 'flyway', 'sql', 'criacao')):
            return raiz
    sys.exit('Pasta flyway/sql não encontrada em ' + origem)

def montar_base_completa(repo, destino):
    base = os.path.join(repo, 'flyway', 'sql')
    vs = sorted(glob.glob(os.path.join(base, 'manutencao', 'V*.sql')),
                key=lambda f: int(re.search(r'V(\d+)__', os.path.basename(f)).group(1)))
    ordem = [os.path.join(base, 'criacao', 'beforeMigrate.sql'),
             *sorted(glob.glob(os.path.join(base, 'criacao', 'B*.sql'))),
             *vs,
             os.path.join(base, 'criacao', 'afterMigrate.sql')]
    con = sqlite3.connect(destino)
    for f in ordem:
        if not os.path.exists(f):
            continue
        sql = open(f, encoding='utf-8').read()
        # o Flyway roda cada migração em transação, onde o PRAGMA não vale;
        # aqui as chaves estrangeiras ficam desligadas e são conferidas no fim
        sql = re.sub(r'(?i)PRAGMA\s+foreign_keys\s*=\s*ON\s*;', 'PRAGMA foreign_keys = OFF;', sql)
        con.execute('PRAGMA foreign_keys = OFF')
        con.executescript(sql)
    con.commit()
    falhas = con.execute('PRAGMA foreign_key_check').fetchall()
    if falhas:
        sys.exit(f'{len(falhas)} violações de chave estrangeira na base gerada')
    return con

TABELAS = [
    'CLASSIFICACAO_TRIBUTARIA', 'SITUACAO_TRIBUTARIA', 'TRIBUTO',
    'TRATAMENTO_CLASSIFICACAO', 'TRATAMENTO_TRIBUTARIO', 'PERCENTUAL_REDUCAO',
    'ALIQUOTA_REFERENCIA', 'ALIQUOTA_PADRAO',
    'NCM_APLICAVEL', 'EXCECAO_NCM_APLICAVEL', 'NBS_APLICAVEL', 'EXCECAO_NBS_APLICAVEL',
    'TIPO_DFE', 'TIPO_DFE_CLASSIFICACAO', 'ANEXO',
    'FUNDAMENTACAO_CLASSIFICACAO', 'FUNDAMENTACAO_LEGAL', 'UF', 'VERSAO_BASE_DADO',
]

def limpar(txt):
    txt = html.unescape(re.sub(r'<[^>]+>', '', txt or ''))
    txt = re.sub(r'^[\s\-–]+', '', txt).strip().rstrip(':').strip()
    return re.sub(r'\s+', ' ', txt)

def gerar(origem, saida):
    repo = localizar_repo(origem)
    tmpdb = tempfile.mktemp(suffix='.db')
    full = montar_base_completa(repo, tmpdb)
    if os.path.exists(saida):
        os.remove(saida)
    out = sqlite3.connect(saida)
    for t in TABELAS:
        ddl = full.execute("select sql from sqlite_master where type='table' and name=?", (t,)).fetchone()
        if not ddl:
            continue
        out.execute(ddl[0])
        cols = [r[1] for r in full.execute(f'pragma table_info("{t}")')]
        rows = full.execute(f'select * from "{t}"').fetchall()
        out.executemany(f'insert into "{t}" values ({",".join("?"*len(cols))})', rows)

    # Itens pesquisáveis: NCM de 8 dígitos e NBS de 9, com a descrição completa
    # (caminho da hierarquia), para a busca por nome do produto ou serviço.
    out.execute('''create table ITEM_BUSCA (TIPO text, CODIGO text, DESCRICAO text,
                   CAMINHO text, BUSCA text, INICIO text, FIM text)''')
    def caminho(tabela, cod_col, desc_col, ini_col, fim_col, codigo, tamanhos):
        partes = []
        for n in tamanhos:
            if n > len(codigo):
                break
            r = full.execute(f'select {desc_col} from {tabela} where {cod_col}=? order by {ini_col} desc limit 1',
                             (codigo[:n],)).fetchone()
            if r:
                d = limpar(r[0])
                if d and d.lower().rstrip('.') not in ('outros', 'outras', 'outro', 'outra', 'demais') and d not in partes:
                    partes.append(d)
        return partes
    import unicodedata
    def normal(s):
        s = unicodedata.normalize('NFKD', s.lower())
        return ''.join(ch for ch in s if not unicodedata.combining(ch))
    for cod, desc, ini, fim in full.execute(
            """select NCM_CD, NCM_DESCRICAO, NCM_INICIO_VIGENCIA, NCM_FIM_VIGENCIA from NCM n
               where length(NCM_CD)=8 and coalesce(NCM_FIM_VIGENCIA,'9999-12-31') >= '2026-01-01'
               and NCM_INICIO_VIGENCIA = (select max(NCM_INICIO_VIGENCIA) from NCM m where m.NCM_CD=n.NCM_CD)"""):
        p = caminho('NCM', 'NCM_CD', 'NCM_DESCRICAO', 'NCM_INICIO_VIGENCIA', 'NCM_FIM_VIGENCIA', cod, [2, 4, 5, 6, 7, 8])
        d = limpar(desc)
        out.execute('insert into ITEM_BUSCA values (?,?,?,?,?,?,?)',
                    ('ncm', cod, d, ' › '.join(p), normal(' '.join(p + [cod])), ini, fim))
    for cod, desc, ini, fim in full.execute(
            """select NBS_CD, NBS_DESCRICAO, NBS_INICIO_VIGENCIA, NBS_FIM_VIGENCIA from NBS n
               where length(NBS_CD)=9 and coalesce(NBS_FIM_VIGENCIA,'9999-12-31') >= '2026-01-01'
               and NBS_INICIO_VIGENCIA = (select max(NBS_INICIO_VIGENCIA) from NBS m where m.NBS_CD=n.NBS_CD)"""):
        p = caminho('NBS', 'NBS_CD', 'NBS_DESCRICAO', 'NBS_INICIO_VIGENCIA', 'NBS_FIM_VIGENCIA', cod, [3, 5, 6, 7, 8, 9])
        d = limpar(desc)
        out.execute('insert into ITEM_BUSCA values (?,?,?,?,?,?,?)',
                    ('nbs', cod, d, ' › '.join(p), normal(' '.join(p + [cod])), ini, fim))
    out.execute('create index ix_busca_cod on ITEM_BUSCA(TIPO, CODIGO)')
    out.execute('create index ix_ncma on NCM_APLICAVEL(NCMA_CLTR_ID)')
    out.execute('create index ix_nbsa on NBS_APLICAVEL(NBSA_CLTR_ID)')
    out.execute('create index ix_pere on PERCENTUAL_REDUCAO(PERE_CLTR_ID, PERE_TBTO_ID)')
    out.execute('create table META (CHAVE text primary key, VALOR text)')
    v = full.execute('select VBDA_VERSAO from VERSAO_BASE_DADO order by VBDA_ID desc limit 1').fetchone() \
        if 'VBDA_VERSAO' in [r[1] for r in full.execute('pragma table_info(VERSAO_BASE_DADO)')] else None
    ult = full.execute('select * from VERSAO_BASE_DADO order by rowid desc limit 1').fetchone()
    out.executemany('insert into META values (?,?)', [
        ('versao_base', str(ult[-1]) if ult else ''),
        ('data_base', str(ult[1])[:10] if ult else ''),
        ('gerado_em', datetime.date.today().isoformat()),
        ('fonte', 'github.com/ReceitaFederal/calculadora-rtc-regime-regular (licença MIT)'),
    ])
    out.commit()
    out.execute('vacuum')
    out.close()
    full.close()
    os.remove(tmpdb)
    print('Base gerada:', saida, round(os.path.getsize(saida) / 1024), 'KB')

if __name__ == '__main__':
    if len(sys.argv) < 2:
        sys.exit(__doc__)
    aqui = os.path.dirname(os.path.abspath(__file__))
    padrao = os.path.join(aqui, '..', 'api', 'dados', 'rtc.sqlite')
    gerar(sys.argv[1], sys.argv[2] if len(sys.argv) > 2 else padrao)
