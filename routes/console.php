<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('biometrics:purge')->dailyAt('03:00');

// Fotos de las checadas (se conservan 5 años): primero se achican las resueltas
// de más de 90 días y después se copian a la carpeta de respaldo, así el
// respaldo ya lleva la versión chica.
Schedule::command('biometrics:compactar-fotos')->dailyAt('03:15')->withoutOverlapping();
Schedule::command('biometrics:respaldar-fotos')->dailyAt('03:45')->withoutOverlapping();

// Umbral default de 60min (config('biometrics.stale_pending_requeue_minutes'))
// deja margen de sobra sobre la ventana normal de reintento de
// VerifyFieldCheckJob (~21.5min) — correrlo cada hora detecta un check
// atascado en pending poco después de cruzar ese umbral sin sobrecargar
// la cola con redespachos redundantes de checks que todavía están
// reintentando normalmente.
Schedule::command('biometrics:requeue-stale-checks')->hourly();

// Recordatorios de Agenda (CRM): granularidad de 5 min es razonable para
// un recordatorio de agenda comercial (llamada/visita en minutos, no en
// horas) sin sobrecargar con corridas más frecuentes.
Schedule::command('agenda:enviar-recordatorios')->everyFiveMinutes();

// Sincronización Agenda -> Outlook (CRM): unidireccional, cada 5 min es
// suficiente margen para reflejar cambios recientes sin saturar Microsoft
// Graph con corridas más frecuentes.
Schedule::command('agenda:sincronizar-outlook')->everyFiveMinutes();

// Sincronización de llamadas Dialpad (CRM): unidireccional, cada 15 min es
// suficiente para que las llamadas recientes aparezcan sin sobrecargar la
// API de Dialpad con corridas más frecuentes.
Schedule::command('crm:sincronizar-dialpad')->everyFifteenMinutes()->withoutOverlapping();

// Alertas de caducidad de inventario: una vez al día, antes de la jornada,
// para que cada encargado vea sus lotes vencidos o por caducar.
Schedule::command('inventario:alertas-caducidad')->dailyAt('07:00');

// Respaldos de la BD: cada minuto crea el programado del día (a la hora de
// los ajustes), procesa los manuales pendientes y aplica la retención. Va por
// el programador y no por la cola porque retry_after (90 s) relanzaría en
// paralelo un volcado largo. Expira el candado a las 3 h por si el proceso muere.
Schedule::command('respaldos:ejecutar')->everyMinute()->withoutOverlapping(180)->runInBackground();

// Portal de vacaciones: borra las sesiones vencidas o revocadas hace más de 7
// días (las vigentes duran 2 h como máximo, así que el volumen es pequeño).
Schedule::command('vacaciones:limpiar-sesiones-portal')->dailyAt('03:30');

// Vacaciones en Outlook: respaldo de la sincronizacion inmediata; agenda las
// que aprobo cada usuario vinculado y borra las canceladas.
Schedule::command('vacaciones:sincronizar-outlook')->everyFiveMinutes()->withoutOverlapping(10);

// Cargas del dispensador de combustible (Triton): cada 15 min se traen las nuevas al libro del tanque.
// Si la sincronización está apagada el comando no hace nada. El candado expira a los 30 min por si el proceso muere.
Schedule::command('combustible:sincronizar-dispensador')->everyFifteenMinutes()->withoutOverlapping(30)->runInBackground();
