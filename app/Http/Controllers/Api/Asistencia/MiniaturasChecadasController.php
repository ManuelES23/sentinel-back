<?php

namespace App\Http\Controllers\Api\Asistencia;

use App\Http\Controllers\Controller;
use App\Services\RH\FotosChecadas;
use App\Services\ThumbnailService;
use App\Support\AccesoFotosAsistencia;
use App\Traits\AuthorizesEnterpriseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Miniaturas por lotes de las fotos del reporte de checador. El ámbito (`sf` o
 * `rh`) lo fija la ruta. Un id que el usuario no puede ver responde igual que
 * uno inexistente: `uri: null`.
 */
class MiniaturasChecadasController extends Controller
{
    use AuthorizesEnterpriseAccess;

    private const LADO = 96;

    private const MENSAJES = [
        'ids.required' => 'Indica las fotos que quieres ver.',
        'ids.array' => 'Indica las fotos que quieres ver.',
        'ids.max' => 'No se pueden pedir más de :max fotos a la vez.',
        'ids.*.required' => 'Los identificadores de foto deben ser números enteros.',
        'ids.*.integer' => 'Los identificadores de foto deben ser números enteros.',
        'ids.*.min' => 'Los identificadores de foto deben ser números enteros.',
    ];

    public function __invoke(
        Request $request,
        FotosChecadas $fotos,
        ThumbnailService $miniaturas,
        string $ambito,
    ): JsonResponse {
        $ids = $this->ids($request);
        $empresas = array_values(array_filter(
            $this->enterpriseIdsWithAccess($request),
            fn ($empresaId) => AccesoFotosAsistencia::permite($request->user(), $ambito, (int) $empresaId),
        ));
        $rutas = $fotos->rutas($ambito, $ids, $empresas);

        return response()->json([
            'success' => true,
            'data' => array_map(fn (int $id) => [
                'id' => $id,
                'uri' => isset($rutas[$id]) ? $miniaturas->makeThumbnailDataUri($rutas[$id], self::LADO) : null,
            ], $ids),
        ])->header('Cache-Control', 'no-store, private');
    }

    /** @return int[] los de `?ids=1,2,3`, sin repetidos */
    private function ids(Request $request): array
    {
        $ids = $request->query('ids');
        $validador = Validator::make(
            ['ids' => is_string($ids) ? explode(',', $ids) : $ids],
            [
                'ids' => 'required|array|max:' . FotosChecadas::MINIATURAS_POR_LOTE,
                'ids.*' => 'required|integer|min:1',
            ],
            self::MENSAJES,
        );

        if ($validador->fails()) {
            throw new ValidationException($validador, response()->json([
                'message' => $validador->errors()->first(),
                'errors' => $validador->errors(),
            ], 422));
        }

        return array_values(array_unique(array_map('intval', $validador->validated()['ids'])));
    }
}
