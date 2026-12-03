<?php

namespace App\Models;

use App\Enums\OcorrenciaStatus;
use App\Enums\TipoImagemOcorrencia;
use App\Support\Sdm\ResolverPropriedades;
use Database\Factories\OcorrenciaFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Ocorrencia extends Model
{
    /** @use HasFactory<OcorrenciaFactory> */
    use HasFactory;

    protected $table = 'ocorrencias';

    // Apenas o importador pode manter a autoria dos campos que ele próprio grava.
    public bool $importandoPropriedadesSdm = false;

    protected static function booted(): void
    {
        static::updating(function (self $ocorrencia): void {
            if ($ocorrencia->importandoPropriedadesSdm) {
                return;
            }

            $rastreio = $ocorrencia->propriedades_sdm_rastreio ?? [];
            foreach (ResolverPropriedades::CAMPOS as $coluna) {
                if ($ocorrencia->isDirty($coluna)) {
                    unset($rastreio['atribuidos'][$coluna]);
                    $rastreio['manuais'][$coluna] = true;
                    $ocorrencia->propriedades_sdm_status = 'parcial';
                }
            }
            if ($rastreio !== ($ocorrencia->propriedades_sdm_rastreio ?? [])) {
                $ocorrencia->propriedades_sdm_rastreio = $rastreio;
            }
        });
    }

    /**
     * @var list<string>
     */
    protected $fillable = [
        'status',
        'titulo',
        'descricao',
        'abertura',
        'violacao_projetada',
        'contrato',
        'prioridade',
        'ordem_prestador',
        'colaborador_id',
        'prestador_nome',
        'prazo_id',
        'responsavel_engenharia_id',
        'disciplina_id',
        'subdisciplina_1_id',
        'subdisciplina_2_id',
        'subdisciplina_3_id',
        'subdisciplina_4_id',
        'subdisciplina_5_id',
        'subdisciplina_6_id',
        'agencia',
        'endereco_id',
        'endereco',
        'email_enviado',
        'email_rat',
        'email_rat_enviado',
        'rat_pdf_path',
        'relatorio_pdf_path',
        'data_chegada',
        'data_saida',
        'comentarios',
        'comentarios_prestador',
        'concluido_por',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OcorrenciaStatus::class,
            'abertura' => 'date',
            'violacao_projetada' => 'datetime',
            'email_enviado' => 'datetime',
            'email_rat_enviado' => 'datetime',
            'data_chegada' => 'date',
            'data_saida' => 'date',
            'propriedades_sdm_importadas_em' => 'datetime',
            'propriedades_sdm_tentada_em' => 'datetime',
            'propriedades_sdm_rastreio' => 'array',
            'ordem_prestador' => 'integer',
        ];
    }

    public function colaborador(): BelongsTo
    {
        return $this->belongsTo(Colaborador::class);
    }

    public function prazo(): BelongsTo
    {
        return $this->belongsTo(Prazo::class);
    }

    public function responsavelEngenharia(): BelongsTo
    {
        return $this->belongsTo(ResponsavelEngenharia::class)->withTrashed();
    }

    public function disciplina(): BelongsTo
    {
        return $this->belongsTo(Disciplina::class);
    }

    public function subdisciplina1(): BelongsTo
    {
        return $this->belongsTo(Disciplina::class, 'subdisciplina_1_id');
    }

    public function subdisciplina2(): BelongsTo
    {
        return $this->belongsTo(Disciplina::class, 'subdisciplina_2_id');
    }

    public function subdisciplina3(): BelongsTo
    {
        return $this->belongsTo(Disciplina::class, 'subdisciplina_3_id');
    }

    public function subdisciplina4(): BelongsTo
    {
        return $this->belongsTo(Disciplina::class, 'subdisciplina_4_id');
    }

    public function subdisciplina5(): BelongsTo
    {
        return $this->belongsTo(Disciplina::class, 'subdisciplina_5_id');
    }

    public function subdisciplina6(): BelongsTo
    {
        return $this->belongsTo(Disciplina::class, 'subdisciplina_6_id');
    }

    public function enderecoVinculado(): BelongsTo
    {
        return $this->belongsTo(Endereco::class, 'endereco_id');
    }

    public static function resolverEnderecoId(?string $agencia): ?int
    {
        if (! $agencia) {
            return null;
        }

        $nome = Str::upper(trim($agencia));

        return Endereco::query()
            ->whereRaw('UPPER(nome) = ?', [$nome])
            ->value('id');
    }

    public function isEmergencial(): bool
    {
        return $this->prazo?->nome === Prazo::EMERGENCIAL;
    }

    public function scopeEmergenciaisFirst(Builder $query): Builder
    {
        return $query->orderByRaw(
            'EXISTS (SELECT 1 FROM prazos WHERE prazos.id = ocorrencias.prazo_id AND prazos.nome = ?) DESC',
            [Prazo::EMERGENCIAL]
        );
    }

    /**
     * Ordenação da lista de atendimentos do prestador: emergenciais primeiro; depois
     * ordem manual crescente; sem ordem por último; empate por data de abertura (mais recente primeiro).
     */
    public function scopeOrdemListaPrestador(Builder $query): Builder
    {
        return $query
            ->emergenciaisFirst()
            ->orderByRaw('(ordem_prestador IS NULL)')
            ->orderBy('ordem_prestador')
            ->orderByDesc('abertura');
    }

    public function concluidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'concluido_por');
    }

    public function imagens(): HasMany
    {
        return $this->hasMany(OcorrenciaImagem::class);
    }

    public function imagemImportacao(): HasOne
    {
        return $this->hasOne(OcorrenciaImagemImportacao::class);
    }

    public function checklistCivil(): HasOne
    {
        return $this->hasOne(OcorrenciaChecklistCivil::class);
    }

    public function checklistEletrica(): HasOne
    {
        return $this->hasOne(OcorrenciaChecklistEletrica::class);
    }

    public function imagensAntes(): HasMany
    {
        return $this->imagens()->where('tipo', TipoImagemOcorrencia::Antes);
    }

    public function imagensDepois(): HasMany
    {
        return $this->imagens()->where('tipo', TipoImagemOcorrencia::Depois);
    }

    public function atendimentoIniciado(): bool
    {
        return $this->data_chegada !== null;
    }

    public function podeConcluir(): bool
    {
        return $this->imagensAntes()->exists()
            && $this->imagensDepois()->exists()
            && $this->email_rat_enviado !== null;
    }

    /**
     * @return array<int, array{antes: OcorrenciaImagem|null, depois: OcorrenciaImagem|null}>
     */
    public function fotoPares(int $minPares = 1): array
    {
        $imagens = $this->imagens;
        $maxPar = max($minPares, (int) $imagens->max('par'));
        $pares = [];

        for ($i = 1; $i <= $maxPar; $i++) {
            $parImagens = $imagens->where('par', $i);
            $pares[$i] = [
                'antes' => $parImagens->firstWhere('tipo', TipoImagemOcorrencia::Antes),
                'depois' => $parImagens->firstWhere('tipo', TipoImagemOcorrencia::Depois),
            ];
        }

        return $pares;
    }

    public function proximoPar(): int
    {
        return ((int) $this->imagens()->max('par')) + 1;
    }

    public function scopeStatus(Builder $query, OcorrenciaStatus $status): Builder
    {
        return $query->where('status', $status);
    }
}
