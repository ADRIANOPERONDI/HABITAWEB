<?php

namespace App\Models;

use App\Libraries\Text\NeighborhoodName;
use CodeIgniter\Model;

/**
 * Cidades da base de endereços do IBGE: quais já foram importadas, quais estão
 * na fila e quais falharam.
 *
 * A fila é a própria coluna `status`, e a posse de uma importação é um UPDATE
 * condicional (ver reservar()) — mesmo raciocínio da trava do sync de
 * integrações: sobrevive a um Fatal Error do PHP, que não passa por
 * catch/finally, porque a reserva vence sozinha.
 */
class GeoMunicipioModel extends Model
{
    public const STATUS_PENDENTE     = 'pendente';
    public const STATUS_IMPORTANDO   = 'importando';
    public const STATUS_IMPORTADO    = 'importado';
    public const STATUS_ERRO         = 'erro';
    public const STATUS_INDISPONIVEL = 'indisponivel';

    /** Depois de quanto tempo uma cidade que falhou volta para a fila. */
    private const NOVA_TENTATIVA_HORAS = 24;

    /** Importação "em andamento" há mais que isto morreu no meio. */
    private const RESERVA_VENCE_MINUTOS = 60;

    protected $table         = 'geo_municipios';
    protected $primaryKey    = 'id';
    protected $returnType    = 'object';
    protected $useTimestamps = true;
    protected $allowedFields = [
        'cidade_key', 'uf', 'cod_ibge', 'status', 'total_enderecos',
        'importado_em', 'tentado_em', 'ultimo_erro',
    ];

    public static function chaveCidade(?string $cidade): string
    {
        return NeighborhoodName::key($cidade);
    }

    public static function uf(?string $uf): string
    {
        return strtoupper(trim((string) $uf));
    }

    public function localizar(?string $cidade, ?string $uf): ?object
    {
        $chave = self::chaveCidade($cidade);
        $uf    = self::uf($uf);

        if ($chave === '' || strlen($uf) !== 2) {
            return null;
        }

        return $this->where('cidade_key', $chave)->where('uf', $uf)->first();
    }

    /**
     * Devolve a linha da cidade, criando como `pendente` se ainda não existe.
     * Null quando falta cidade ou a UF não tem 2 letras — sem UF não há como
     * saber de qual das cidades homônimas se trata.
     */
    public function garantir(?string $cidade, ?string $uf): ?object
    {
        $existente = $this->localizar($cidade, $uf);

        if ($existente !== null) {
            return $existente;
        }

        $chave = self::chaveCidade($cidade);
        $uf    = self::uf($uf);

        if ($chave === '' || strlen($uf) !== 2) {
            return null;
        }

        // ON CONFLICT: sync e cron podem registrar a mesma cidade ao mesmo tempo.
        $agora = date('Y-m-d H:i:s');
        $this->db->query(
            'INSERT INTO geo_municipios (cidade_key, uf, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (cidade_key, uf) DO NOTHING',
            [$chave, $uf, self::STATUS_PENDENTE, $agora, $agora]
        );

        return $this->localizar($cidade, $uf);
    }

    /**
     * Cidades que o cron deve importar agora: as pendentes, as que falharam há
     * mais de um dia e as que ficaram "importando" porque o processo morreu.
     *
     * @return list<object>
     */
    public function fila(int $limite = 3): array
    {
        $erroAntes    = date('Y-m-d H:i:s', time() - self::NOVA_TENTATIVA_HORAS * 3600);
        $reservaAntes = date('Y-m-d H:i:s', time() - self::RESERVA_VENCE_MINUTOS * 60);

        return $this->groupStart()
                ->where('status', self::STATUS_PENDENTE)
                ->orGroupStart()
                    ->where('status', self::STATUS_ERRO)
                    ->where('tentado_em <', $erroAntes)
                ->groupEnd()
                ->orGroupStart()
                    ->where('status', self::STATUS_IMPORTANDO)
                    ->where('tentado_em <', $reservaAntes)
                ->groupEnd()
            ->groupEnd()
            ->orderBy('id', 'ASC')
            ->findAll(max(1, $limite));
    }

    /**
     * Toma posse da importação com um UPDATE condicional: 1 linha afetada =
     * é minha. Duas passadas do cron sobre a mesma cidade não baixam o arquivo
     * duas vezes, e uma reserva abandonada (processo morto) vence sozinha.
     */
    public function reservar(int $id): bool
    {
        $agora = date('Y-m-d H:i:s');
        $vence = date('Y-m-d H:i:s', time() - self::RESERVA_VENCE_MINUTOS * 60);

        $this->db->query(
            'UPDATE geo_municipios SET status = ?, tentado_em = ?, updated_at = ?
              WHERE id = ? AND (status <> ? OR tentado_em IS NULL OR tentado_em < ?)',
            [self::STATUS_IMPORTANDO, $agora, $agora, $id, self::STATUS_IMPORTANDO, $vence]
        );

        return $this->db->affectedRows() === 1;
    }
}
