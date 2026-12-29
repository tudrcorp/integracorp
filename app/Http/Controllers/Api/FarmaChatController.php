<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateApiPartner;
use App\Http\Requests\ApiPartners\FarmaChatUrgentRequest;
use App\Support\ApiPartners\FarmaChatTitularLookup;
use App\Support\CrmInbox\CrmFarmaChatUrgent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * FarmaChat (línea de medicamentos de Farmadoc) consulta a IntegraCorp:
 * - quién es el titular (ficha mínima: afiliación, empresa, plan y vigencia), y
 * - pasa a la guardia nocturna de MediChat los urgentes que llegan fuera de horario.
 *
 * Token, permisos, límite y bitácora: {@see AuthenticateApiPartner}.
 */
class FarmaChatController extends Controller
{
    public function titular(Request $request, string $cedula): JsonResponse
    {
        $result = FarmaChatTitularLookup::find($cedula);
        AuthenticateApiPartner::recordCount($request, $result['encontrado'] ? 1 : 0);

        return response()->json(['data' => $result]);
    }

    public function urgent(FarmaChatUrgentRequest $request): JsonResponse
    {
        /** @var array{reference: string, phone: string, name?: string|null, document_number?: string|null, summary?: string|null, conversation_id?: int|null} $data */
        $data = $request->validated();
        $result = CrmFarmaChatUrgent::receive($data);

        if ($result['ok'] !== true) {
            return AuthenticateApiPartner::error($result['status'], $result['reason'], $result['message']);
        }

        AuthenticateApiPartner::recordCount($request, 1);

        return response()->json(['data' => [
            'reference' => $data['reference'],
            'handoff_id' => $result['handoff_id'],
            'existing' => $result['existing'],
            'line' => $result['line'],
        ]], $result['existing'] ? 200 : 201);
    }
}
