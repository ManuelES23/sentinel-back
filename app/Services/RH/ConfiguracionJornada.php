<?php

namespace App\Services\RH;

use App\Models\AsistenciaJornadaConfig;
use App\Models\SfPositionGroup;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Configuración de jornada del Reporte de checador, por empresa y por pantalla
 * (`sf` | `rh`). Sin fila guardada se devuelve una instancia sin guardar con los
 * valores por omisión: sin comida, umbral de 6 h y 8 h de lunes a sábado.
 */
class ConfiguracionJornada
{
    public const UMBRAL_COMIDA_MINUTOS = 360;

    public const JORNADA_MINUTOS = 480;

    public const DIAS_JORNADA = [1, 2, 3, 4, 5, 6];

    public function para(int $empresaId, string $ambito): AsistenciaJornadaConfig
    {
        return $this->paraVarias([$empresaId], $ambito)[$empresaId];
    }

    /**
     * @param  array<int>  $empresaIds
     * @return array<int, AsistenciaJornadaConfig> por id de empresa, con `grupos` cargados
     */
    public function paraVarias(array $empresaIds, string $ambito): array
    {
        $guardadas = AsistenciaJornadaConfig::with('grupos')
            ->whereIn('enterprise_id', $empresaIds)
            ->where('ambito', $ambito)
            ->get()
            ->keyBy('enterprise_id');

        $configs = [];
        foreach ($empresaIds as $id) {
            $configs[(int) $id] = $guardadas->get($id) ?? $this->porOmision((int) $id, $ambito);
        }

        return $configs;
    }

    /**
     * Guarda la configuración. Si `$datos` trae `grupos`, reemplaza las comidas
     * por grupo: las que no vengan o vengan en null se borran (usan la general).
     */
    public function guardar(int $empresaId, string $ambito, array $datos): AsistenciaJornadaConfig
    {
        return DB::transaction(function () use ($empresaId, $ambito, $datos) {
            $dias = array_map('intval', $datos['dias_jornada']);
            sort($dias);

            $config = AsistenciaJornadaConfig::updateOrCreate(
                ['enterprise_id' => $empresaId, 'ambito' => $ambito],
                [
                    'comida_minutos' => $datos['comida_minutos'] ?? null,
                    'umbral_comida_minutos' => $datos['umbral_comida_minutos'],
                    'jornada_minutos' => $datos['jornada_minutos'],
                    'dias_jornada' => $dias,
                ]
            );

            if (array_key_exists('grupos', $datos)) {
                $this->reemplazarGrupos($config, $datos['grupos'] ?? []);
            }

            return $config->load('grupos');
        });
    }

    /** Minutos de comida del grupo si tiene fila; si no, la comida general. */
    public function comidaDeGrupo(AsistenciaJornadaConfig $config, ?int $grupoId): ?int
    {
        $propia = $grupoId === null ? null : $config->grupos->firstWhere('sf_position_group_id', $grupoId);

        return $propia ? $propia->comida_minutos : $config->comida_minutos;
    }

    private function porOmision(int $empresaId, string $ambito): AsistenciaJornadaConfig
    {
        $config = new AsistenciaJornadaConfig([
            'enterprise_id' => $empresaId,
            'ambito' => $ambito,
            'comida_minutos' => null,
            'umbral_comida_minutos' => self::UMBRAL_COMIDA_MINUTOS,
            'jornada_minutos' => self::JORNADA_MINUTOS,
            'dias_jornada' => self::DIAS_JORNADA,
        ]);

        return $config->setRelation('grupos', new Collection());
    }

    /** Fila por fila (no en bloque) para que Loggable registre cada cambio. */
    private function reemplazarGrupos(AsistenciaJornadaConfig $config, array $grupos): void
    {
        $minutos = collect($grupos)
            ->filter(fn ($g) => isset($g['comida_minutos']))
            ->pluck('comida_minutos', 'id');

        // Solo grupos de la empresa de esta configuración.
        $propios = SfPositionGroup::forEnterprise($config->enterprise_id)
            ->whereIn('id', $minutos->keys())
            ->pluck('id');

        // Se borra por grupo: except() de Eloquent filtraría por el id de la fila.
        $config->grupos()->get()
            ->reject(fn ($fila) => $propios->contains($fila->sf_position_group_id))
            ->each->delete();

        foreach ($propios as $grupoId) {
            $config->grupos()->updateOrCreate(
                ['sf_position_group_id' => $grupoId],
                ['comida_minutos' => (int) $minutos[$grupoId]]
            );
        }
    }
}
