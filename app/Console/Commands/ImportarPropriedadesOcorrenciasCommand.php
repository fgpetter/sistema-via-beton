<?php

namespace App\Console\Commands;

use App\Models\Ocorrencia;
use App\Support\Sdm\ResolverPropriedades;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;
use Throwable;

class ImportarPropriedadesOcorrenciasCommand extends Command
{
    protected $signature = 'ocorrencias:importar-propriedades
                            {arquivo? : Caminho do JSON (padrão: temp/ocorrencias.json)}
                            {--numero=* : Restringe aos números informados, pode repetir}
                            {--reprocessar : Reavalia inclusive entradas concluídas sem mudança}
                            {--dry-run : Simula sem salvar dados ou marcar ocorrências}';

    protected $description = 'Reconcilia propriedades SDM preservando alterações manuais e registrando pendências';

    private const string VERSAO = '2';

    public function handle(ResolverPropriedades $resolver): int
    {
        $arquivo = $this->argument('arquivo') ?? base_path('temp/ocorrencias.json');
        $simular = (bool) $this->option('dry-run');
        $execucao = (string) Str::uuid();
        $logger = Log::build([
            'driver' => 'single',
            'path' => storage_path('logs/importar-propriedades-ocorrencias.log'),
            'locking' => true,
        ]);
        $contexto = ['execucao_id' => $execucao, 'versao_importador' => self::VERSAO, 'arquivo' => $arquivo, 'simulacao' => $simular];
        $logger->info('sdm.importacao.iniciada', $contexto);

        try {
            // Hash e registros sempre pertencem aos mesmos bytes, mesmo durante uma coleta concorrente.
            if (! File::isFile($arquivo) || ! File::isReadable($arquivo)) {
                throw new RuntimeException("Arquivo inexistente ou sem permissão de leitura: {$arquivo}");
            }
            $conteudo = File::get($arquivo);
            $dados = json_decode($conteudo, flags: JSON_THROW_ON_ERROR);
            if (! $dados instanceof stdClass || ! ($dados->ocorrencias ?? null) instanceof stdClass) {
                throw new RuntimeException('JSON inválido: esperado objeto ocorrencias.');
            }
            $contexto['arquivo_sha256'] = hash('sha256', $conteudo);
            $ocorrencias = (array) $dados->ocorrencias;
            $numeros = $this->option('numero');
            foreach ($numeros as $numero) {
                if (! preg_match('/^[1-9][0-9]*$/', $numero) || ! array_key_exists($numero, $ocorrencias)) {
                    throw new RuntimeException("Número inválido ou ausente no JSON: {$numero}");
                }
            }
            if ($numeros !== []) {
                $ocorrencias = array_intersect_key($ocorrencias, array_flip($numeros));
            }
            $catalogos = $resolver->catalogos();
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            $logger->error('sdm.importacao.falhou', $contexto + ['erro' => $e->getMessage()]);

            return self::FAILURE;
        }

        $totais = ['concluida' => 0, 'parcial' => 0, 'ignorada' => 0, 'nao_encontrada' => 0, 'falhou' => 0];
        foreach ($ocorrencias as $id => $entrada) {
            $identificacao = $contexto + ['ocorrencia' => $id];
            if (! preg_match('/^[1-9][0-9]*$/', (string) $id)
                || ! $entrada instanceof stdClass || ! ($entrada->propriedades ?? null) instanceof stdClass) {
                $totais['falhou']++;
                $logger->error('sdm.ocorrencia.invalida', $identificacao);
                $this->error("Ocorrência {$id}: estrutura inválida.");

                continue;
            }
            $identificacao['propriedades_recebidas'] = array_intersect_key((array) $entrada->propriedades, ResolverPropriedades::CAMPOS);
            try {
                $hash = hash('sha256', json_encode($entrada->propriedades, JSON_THROW_ON_ERROR));
                $coleta = ($entrada->coleta ?? null) instanceof stdClass ? (array) $entrada->coleta : [];
                $identificacao['coleta'] = $coleta;
                if (isset($coleta['ocorrencia']) && (string) $coleta['ocorrencia'] !== (string) $id) {
                    throw new RuntimeException('Identidade da captura diverge do número da ocorrência.');
                }
                $resultado = DB::transaction(function () use ($id, $entrada, $resolver, $catalogos, $simular, $hash, $coleta, $execucao): array {
                    $ocorrencia = Ocorrencia::query()->lockForUpdate()->find($id);
                    if ($ocorrencia === null) {
                        return ['status' => 'nao_encontrada'];
                    }
                    $anterior = $ocorrencia->propriedades_sdm_rastreio ?? [];
                    if (! $this->option('reprocessar') && $ocorrencia->propriedades_sdm_status === 'concluida'
                        && ($anterior['propriedades_sha256'] ?? null) === $hash
                        && ($anterior['versao_importador'] ?? null) === self::VERSAO) {
                        return ['status' => 'ignorada'];
                    }
                    if (isset($coleta['capturada_em'], $anterior['coleta']['capturada_em'])
                        && Carbon::parse($coleta['capturada_em'])->lt(Carbon::parse($anterior['coleta']['capturada_em']))) {
                        return ['status' => 'ignorada', 'motivo' => 'captura_antiga'];
                    }
                    $resultado = $resolver->resolver($ocorrencia, $entrada->propriedades, $catalogos);
                    // Uma categoria explicitamente sem propriedades é válida; campos ausentes em outras capturas são pendências.
                    if (($coleta['sem_propriedades'] ?? false) === true && (array) $entrada->propriedades === []) {
                        $resultado['status'] = 'concluida';
                        $resultado['campos'] = [];
                    }
                    $resultado['atrasada'] = isset($coleta['capturada_em'])
                        && Carbon::parse($coleta['capturada_em'])->lt(now()->subHours(8));
                    if (! $simular) {
                        $ocorrencia->importandoPropriedadesSdm = true;
                        foreach ($resultado['alteracoes'] as $coluna => $valor) {
                            $ocorrencia->{$coluna} = $valor;
                        }
                        $ocorrencia->propriedades_sdm_status = $resultado['status'];
                        $ocorrencia->propriedades_sdm_tentada_em = now();
                        $ocorrencia->propriedades_sdm_rastreio = [
                            'execucao_id' => $execucao,
                            'versao_importador' => self::VERSAO,
                            'propriedades_sha256' => $hash,
                            'coleta' => $coleta,
                            'campos' => $resultado['campos'],
                            'atribuidos' => $resultado['atribuidos'],
                            'manuais' => $resultado['manuais'],
                        ];
                        if ($resultado['status'] === 'concluida') {
                            $ocorrencia->propriedades_sdm_importadas_em = now();
                        }
                        if (! $ocorrencia->save()) {
                            throw new RuntimeException('Não foi possível salvar a ocorrência.');
                        }
                    }

                    return $resultado;
                });
            } catch (Throwable $e) {
                $totais['falhou']++;
                $logger->error('sdm.ocorrencia.falhou', $identificacao + ['erro' => $e->getMessage()]);
                $this->error("Ocorrência {$id}: {$e->getMessage()}");
                if (! $simular) {
                    try {
                        DB::transaction(function () use ($id): void {
                            $ocorrencia = Ocorrencia::query()->lockForUpdate()->find($id);
                            if ($ocorrencia !== null) {
                                $ocorrencia->propriedades_sdm_status = 'falhou';
                                $ocorrencia->propriedades_sdm_tentada_em = now();
                                $ocorrencia->saveOrFail();
                            }
                        });
                    } catch (Throwable $falhaRegistro) {
                        $logger->error('sdm.ocorrencia.falha_ao_registrar_estado', $identificacao + ['erro' => $falhaRegistro->getMessage()]);
                    }
                }

                continue;
            }

            $totais[$resultado['status']]++;
            $nivel = in_array($resultado['status'], ['parcial', 'nao_encontrada']) ? 'warning' : 'info';
            $evento = $identificacao + $resultado;
            // Em simulação, "gravado" deve refletir o banco, e não a proposta.
            if ($simular) {
                foreach ($evento['campos'] ?? [] as $campo => $detalhes) {
                    $evento['campos'][$campo]['gravado'] = $detalhes['anterior'];
                }
            }
            $logger->log($nivel, 'sdm.ocorrencia.resultado', $evento);
            if ($resultado['atrasada'] ?? false) {
                $logger->warning('sdm.alerta.coleta_sem_importacao_por_8h', $identificacao);
                Log::warning('SDM: captura aguardou mais de 8 horas por reconciliação.', $identificacao);
            }
            $this->line("Ocorrência {$id}: ".($simular ? 'simulação — ' : '').$resultado['status']);
            foreach ($resultado['campos'] ?? [] as $origem => $campo) {
                $this->line("  {$origem}: {$campo['status']} (atual=".json_encode($campo['anterior']).'; proposto='.json_encode($campo['proposto']).')');
            }
        }

        $logger->info('sdm.importacao.resumo', $contexto + ['totais' => $totais]);
        $this->info(json_encode($totais, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        if ($totais['parcial'] + $totais['nao_encontrada'] + $totais['falhou'] > 0) {
            Log::warning('SDM: importação com pendências; consultar log de propriedades.', $contexto + ['totais' => $totais]);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
