<?php

namespace App\Console\Commands;

use App\Models\Ocorrencia;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use stdClass;
use Throwable;

class AuditarImportacaoSdmCommand extends Command
{
    protected $signature = 'ocorrencias:auditar-importacao-sdm
                            {arquivo? : Caminho do JSON (padrão: temp/ocorrencias.json)}
                            {--horas=8 : Prazo máximo para reconciliar uma captura}';

    protected $description = 'Alerta sobre capturas SDM que continuam sem reconciliação após o prazo';

    public function handle(): int
    {
        $arquivo = $this->argument('arquivo') ?? base_path('temp/ocorrencias.json');
        $horas = filter_var($this->option('horas'), FILTER_VALIDATE_INT);
        if ($horas === false || $horas < 1) {
            $this->error('--horas deve ser um inteiro positivo.');

            return self::FAILURE;
        }
        $logger = Log::build(['driver' => 'single', 'path' => storage_path('logs/importar-propriedades-ocorrencias.log'), 'locking' => true]);
        try {
            $dados = json_decode(File::get($arquivo), flags: JSON_THROW_ON_ERROR);
            if (! $dados instanceof stdClass || ! ($dados->ocorrencias ?? null) instanceof stdClass) {
                throw new \RuntimeException('JSON inválido: esperado objeto ocorrencias.');
            }
            $alertas = [];
            foreach ($dados->ocorrencias as $numero => $entrada) {
                if (! preg_match('/^[1-9][0-9]*$/', (string) $numero) || ! $entrada instanceof stdClass
                    || ! ($entrada->propriedades ?? null) instanceof stdClass) {
                    $alertas[] = ['ocorrencia' => $numero, 'motivo' => 'entrada_invalida'];

                    continue;
                }
                if (! isset($entrada->coleta->capturada_em)) {
                    $alertas[] = ['ocorrencia' => $numero, 'motivo' => 'captura_sem_data_requer_recoleta'];

                    continue;
                }
                if (Carbon::parse($entrada->coleta->capturada_em)->gte(now()->subHours($horas))) {
                    continue;
                }
                $ocorrencia = Ocorrencia::query()->find($numero);
                $hash = hash('sha256', json_encode($entrada->propriedades, JSON_THROW_ON_ERROR));
                if ($ocorrencia === null || $ocorrencia->propriedades_sdm_status !== 'concluida'
                    || ($ocorrencia->propriedades_sdm_rastreio['propriedades_sha256'] ?? null) !== $hash) {
                    $alertas[] = ['ocorrencia' => $numero, 'coleta_id' => $entrada->coleta->execucao_id ?? null,
                        'capturada_em' => $entrada->coleta->capturada_em,
                        'motivo' => $ocorrencia?->propriedades_sdm_status ?? 'nao_encontrada'];
                }
            }
            if ($alertas !== []) {
                $contexto = ['arquivo' => $arquivo, 'prazo_horas' => $horas, 'pendencias' => $alertas];
                $logger->warning('sdm.alerta.reconciliacao_atrasada', $contexto);
                Log::warning('SDM: capturas sem reconciliação; verificar log de propriedades.', $contexto);
                $this->warn(count($alertas).' captura(s) requerem atenção; consulte o log de propriedades.');

                return self::FAILURE;
            }
            $this->info('Nenhuma captura SDM com reconciliação atrasada.');

            return self::SUCCESS;
        } catch (Throwable $e) {
            $logger->error('sdm.auditoria.falhou', ['arquivo' => $arquivo, 'erro' => $e->getMessage()]);
            Log::error('SDM: falha ao auditar reconciliação.', ['erro' => $e->getMessage()]);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
