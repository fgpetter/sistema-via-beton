<?php

namespace App\Support\Sdm;

use App\Models\Disciplina;
use App\Models\Ocorrencia;
use App\Models\ResponsavelEngenharia;
use Illuminate\Support\Str;
use stdClass;

class ResolverPropriedades
{
    public const array CAMPOS = [
        'gestor_banrisul' => 'responsavel_engenharia_id',
        'disciplina' => 'disciplina_id',
        'subdisciplina' => 'subdisciplina_1_id',
        'subdisciplina_2' => 'subdisciplina_2_id',
        'subdisciplina_3' => 'subdisciplina_3_id',
        'subdisciplina_4' => 'subdisciplina_4_id',
        'subdisciplina_5' => 'subdisciplina_5_id',
        'subdisciplina_6' => 'subdisciplina_6_id',
    ];

    public function catalogos(): array
    {
        $catalogos = ['gestores' => [], 'disciplinas' => [], 'subdisciplinas' => []];
        foreach (ResponsavelEngenharia::withTrashed()->get(['id', 'nome']) as $responsavel) {
            $catalogos['gestores'][$this->normalizar($responsavel->nome)][] = $responsavel->id;
        }
        foreach (Disciplina::query()->get(['id', 'disciplina', 'subdisciplina']) as $disciplina) {
            $tipo = $disciplina->subdisciplina ? 'subdisciplinas' : 'disciplinas';
            $catalogos[$tipo][$this->normalizar($disciplina->disciplina)][] = $disciplina->id;
        }

        return $catalogos;
    }

    public function resolver(Ocorrencia $ocorrencia, stdClass $propriedades, array $catalogos): array
    {
        $rastreio = $ocorrencia->propriedades_sdm_rastreio ?? [];
        $atribuidos = $rastreio['atribuidos'] ?? [];
        $manuais = $rastreio['manuais'] ?? [];
        $alteracoes = $campos = [];
        $parcial = false;

        foreach (self::CAMPOS as $origem => $destino) {
            $valor = $propriedades->{$origem} ?? null;
            $anterior = $ocorrencia->{$destino};
            $proposto = null;
            $tipo = match ($origem) {
                'gestor_banrisul' => 'gestores',
                'disciplina' => 'disciplinas',
                default => 'subdisciplinas',
            };
            // A comparação também protege alterações feitas fora dos eventos Eloquent.
            if (array_key_exists($destino, $atribuidos) && (string) $anterior !== (string) $atribuidos[$destino]) {
                unset($atribuidos[$destino]);
                $manuais[$destino] = true;
            }

            if (! property_exists($propriedades, $origem)) {
                $status = 'ausente_na_captura';
                $parcial = true;
            } elseif ($valor === null || (is_string($valor) && Str::squish($valor) === '')) {
                $status = 'vazio_na_fonte';
            } elseif (! is_string($valor)) {
                $status = 'tipo_invalido';
                $parcial = true;
            } else {
                $ids = $catalogos[$tipo][$this->normalizar($valor)] ?? [];
                if (count($ids) !== 1) {
                    $status = $ids === [] ? 'sem_correspondencia' : 'ambiguo';
                    $parcial = true;
                } else {
                    $proposto = $ids[0];
                    if ((string) $anterior === (string) $proposto) {
                        // Igualdade não prova autoria: não assumir um campo preexistente.
                        $status = 'ja_correspondente';
                    } elseif (isset($manuais[$destino]) || ($anterior !== null && ! array_key_exists($destino, $atribuidos))) {
                        $status = 'preservado_manual';
                        $parcial = true;
                    } else {
                        $alteracoes[$destino] = $proposto;
                        $atribuidos[$destino] = $proposto;
                        $status = 'associado';
                    }
                }
            }
            $campos[$origem] = [
                'coluna' => $destino,
                'recebido' => $valor,
                'anterior' => $anterior,
                'proposto' => $proposto,
                'gravado' => $alteracoes[$destino] ?? $anterior,
                'status' => $status,
            ];
        }

        return [
            'status' => $parcial ? 'parcial' : 'concluida',
            'campos' => $campos,
            'alteracoes' => $alteracoes,
            'atribuidos' => $atribuidos,
            'manuais' => $manuais,
        ];
    }

    private function normalizar(string $nome): string
    {
        return Str::lower(Str::ascii(Str::squish($nome), 'pt'));
    }
}
