<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Mail\PruebaConfiguracionCorreo;
use App\Models\ActivityLog;
use App\Services\MailSettings;
use App\Services\SettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Ajustes del sistema (/admin/settings): sesión, contraseñas y correo.
 */
class SystemSettingsController extends Controller
{
    public function __construct(private SettingsService $settings, private MailSettings $mail)
    {
    }

    public function show(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->settings->forClient()]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = Validator::make(
            $request->all(),
            SettingsService::rulesForRequest(),
            SettingsService::messagesForRequest(),
            SettingsService::attributesForRequest(),
        )->after(function ($v) use ($request) {
            $errores = $this->settings->erroresCorreo(Arr::dot($request->input()), $this->settings->all());
            foreach ($errores as $clave => $mensaje) {
                $v->errors()->add($clave, $mensaje);
            }
        })->validate();

        $cambios = $this->settings->update(Arr::dot($validated), $request->user());

        if ($cambios['despues'] !== []) {
            ActivityLog::log('settings_update', 'system_settings', null, $cambios['antes'], $cambios['despues']);
        }

        $this->mail->apply();

        return response()->json([
            'success' => true,
            'message' => 'Ajustes guardados.',
            'data' => $this->settings->forClient(),
        ]);
    }

    public function sendTestMail(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'to' => 'nullable|email|max:255',
            'via' => 'nullable|in:graph,smtp',
        ]);
        $to = $validated['to'] ?? $request->user()->email;
        $via = $validated['via'] ?? $this->settings->get('mail.transport');
        $canal = $via === 'graph' ? 'Microsoft Graph' : 'SMTP';

        if (! $this->settings->get('mail.enabled')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Activa y guarda la configuración SMTP antes de probarla.',
            ], 422);
        }

        if ($via === 'graph' && ! $this->settings->graphListo()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Faltan las credenciales de Microsoft Graph en el servidor (.env).',
            ], 422);
        }

        if ($via === 'smtp' && blank($this->settings->get('mail.host'))) {
            return response()->json([
                'status' => 'error',
                'message' => 'Configura el servidor SMTP antes de probarlo.',
            ], 422);
        }

        $this->mail->apply();

        // Mailer explícito, nunca la cadena de respaldo: la prueba de Graph tiene
        // que probar Graph. graph_prueba no escribe ni borra el aviso de fallo.
        try {
            Mail::mailer($via === 'graph' ? 'graph_prueba' : 'smtp')->to($to)->send(new PruebaConfiguracionCorreo());
        } catch (Throwable $e) {
            ActivityLog::log('mail_test', 'system_settings', null, null, ['to' => $to, 'via' => $via, 'ok' => false]);

            $detalle = $e->getMessage();
            foreach ([(string) $this->settings->get('mail.password'), (string) config('services.microsoft_mail.client_secret')] as $secreto) {
                if ($secreto !== '') {
                    $detalle = str_replace($secreto, '***', $detalle);
                }
            }

            return response()->json([
                'status' => 'error',
                'message' => "No se pudo enviar por {$canal}: ".$detalle,
            ], 422);
        }

        ActivityLog::log('mail_test', 'system_settings', null, null, ['to' => $to, 'via' => $via, 'ok' => true]);

        return response()->json([
            'success' => true,
            'message' => "Correo de prueba enviado a {$to} por {$canal}.",
        ]);
    }
}
