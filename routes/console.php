<?php

use App\Enums\SystemNotificationKey;
use App\Jobs\AnulateAgentQuotes;
use App\Jobs\BackupDatabase;
use App\Jobs\DispatchScheduledMassNotifications;
use App\Jobs\ExpireOperationServiceOrders;
use App\Jobs\SweepServiceOrderPatientNotificationsJob;
use App\Jobs\ExportCorporateAffiliations;
use App\Jobs\ExportIndividualAffiliations;
use App\Jobs\ExportScheduledEntity;
use App\Jobs\MarkHelpdeskSlaBreachesJob;
use App\Jobs\PrepareAffiliationCorporateRenovations;
use App\Jobs\PrepareAffiliationRenovations;
use App\Jobs\ReconcileOrphanedMassNotificationEmails;
use App\Jobs\RefreshFarmadocOrderStatuses;
use App\Jobs\RefreshFarmadocTransferOrderStatuses;
use App\Jobs\RegenerateSupplierReportPdfJob;
use App\Jobs\ScanAffiliationDateInconsistenciesJob;
use App\Jobs\ScanPersonIdentityFindingsJob;
use App\Jobs\SendCollaboratorAnniversaryNotification;
use App\Jobs\SendDailyAuditSummary;
use App\Jobs\SendIndividualQuoteDayFiveFollowUp;
use App\Jobs\SendIndividualQuoteDayNineFollowUp;
use App\Jobs\SendIndividualQuoteDaySevenFollowUp;
use App\Jobs\SendIndividualQuoteDayThreeFollowUp;
use App\Jobs\SendIndividualQuoteDayTwelveFollowUp;
use App\Jobs\SendNotificationBirthday;
use App\Jobs\SendOperationInventoryLowStockAlert;
use App\Jobs\UpdateAffiliateIlsRemainingDays;
use App\Jobs\UpdateAnnualCollectionRemainingDays;
use App\Support\IndividualQuotes\IndividualQuoteFollowUp;
use App\Support\SystemNotificationRecipients;
use Illuminate\Support\Facades\Schedule;

$individualQuoteFollowUpIsActive = static fn (): bool => IndividualQuoteFollowUp::isSchedulingActive()
    && SystemNotificationRecipients::isActive(SystemNotificationKey::IndividualQuoteFollowUp);

$agentQuoteAnulationIsActive = static fn (): bool => SystemNotificationRecipients::isActive(SystemNotificationKey::AgentQuoteAnulation);
$databaseBackupIsActive = static fn (): bool => SystemNotificationRecipients::isActive(SystemNotificationKey::DatabaseBackup);
$structureBackupIsActive = static fn (): bool => SystemNotificationRecipients::isActive(SystemNotificationKey::StructureBackup);
$dailyAuditSummaryIsActive = static fn (): bool => SystemNotificationRecipients::isActive(SystemNotificationKey::DailyAuditSummary);
$operationInventoryLowStockIsActive = static fn (): bool => SystemNotificationRecipients::isActive(SystemNotificationKey::OperationInventoryLowStock);

/**
 * Tarea que se ejecuta para enviar las tarjetas de cumpleaños.
 * Se ejecuta todos los días a las 8:00am.
 * Copias testigo y resumen de ejecución: Centro de notificaciones
 * (Copia testigo cumpleaños / Resumen cumpleaños).
 */
Schedule::job(new SendNotificationBirthday, 'system')->dailyAt('8:00');

/**
 * Seguimiento WhatsApp de cotizaciones individuales PRE-APROBADA creadas hace 3 días.
 * Agrupa por agente o agencia y notifica al teléfono del agente (agent_id) o de la agencia (code_agency).
 * Activo a partir de config individual-quotes.follow_up_scheduling_start_date
 * y del interruptor del Centro de notificaciones.
 */
Schedule::job(new SendIndividualQuoteDayThreeFollowUp, 'system')
    ->dailyAt('8:00')
    ->when($individualQuoteFollowUpIsActive);

/**
 * Seguimiento WhatsApp de cotizaciones individuales PRE-APROBADA creadas hace 5 días.
 * Envía mensaje explicativo y video informativo.
 */
Schedule::job(new SendIndividualQuoteDayFiveFollowUp, 'system')
    ->dailyAt('8:10')
    ->when($individualQuoteFollowUpIsActive);

/**
 * Seguimiento WhatsApp de cotizaciones individuales PRE-APROBADA creadas hace 7 días.
 * Envía mensaje e imágenes informativas (adquisición del plan y métodos de pago).
 */
Schedule::job(new SendIndividualQuoteDaySevenFollowUp, 'system')
    ->dailyAt('8:20')
    ->when($individualQuoteFollowUpIsActive);

/**
 * Seguimiento WhatsApp de cotizaciones individuales PRE-APROBADA creadas hace 9 días.
 * Envía mensaje y flyer de beneficios (flayer.pdf).
 */
Schedule::job(new SendIndividualQuoteDayNineFollowUp, 'system')
    ->dailyAt('8:30')
    ->when($individualQuoteFollowUpIsActive);

/**
 * Seguimiento WhatsApp de cotizaciones individuales PRE-APROBADA creadas hace 12 días.
 * Recordatorio de vencimiento próximo de la cotización.
 */
Schedule::job(new SendIndividualQuoteDayTwelveFollowUp, 'system')
    ->dailyAt('8:40')
    ->when($individualQuoteFollowUpIsActive);

/**
 * Notificaciones de aniversario de colaboradores (día y mes de fechaIngreso = hoy).
 * Envía email y WhatsApp a cada colaborador que cumple años en la empresa.
 * Se ejecuta todos los días a las 8:00.
 */
Schedule::job(new SendCollaboratorAnniversaryNotification, 'system')->dailyAt('8:00');

/**
 * Tarea para recalcular días restantes hacia el próximo mes en false
 * de la cobranza anual. Se ejecuta todos los días a las 6:00am.
 */
Schedule::job(new UpdateAnnualCollectionRemainingDays, 'system')->dailyAt('6:00');

/**
 * Prepara renovaciones individuales: recalcula tarifas por edad y crea registro en renovations
 * cuando faltan 30 o más días para la fecha de renovación (effective_date + 1 año).
 */
Schedule::job(new PrepareAffiliationRenovations, 'renovations')->dailyAt('6:00');

/**
 * Prepara renovaciones corporativas: recalcula tarifas por edad y crea registro en renovation_corporates
 * cuando faltan 30 o menos días para la fecha de renovación (effective_date + 1 año).
 */
Schedule::job(new PrepareAffiliationCorporateRenovations, 'renovations')->dailyAt('6:00');

/**
 * Recalcula días restantes hasta dateEnd (vaucher ILS) en familiares afiliados.
 * Se ejecuta todos los días a las 6:00.
 */
Schedule::job(new UpdateAffiliateIlsRemainingDays, 'system')->dailyAt('6:00');

/**
 * Tarea que anula cotizaciones individuales generadas por el agente.
 * Se ejecuta todos los días a las 23:00:00.
 * Actualiza status a ANULADA, elimina el PDF en storage/app/public/quotes
 * y notifica el resumen a los destinatarios del Centro de notificaciones (agent_quote_anulation).
 */
Schedule::job(new AnulateAgentQuotes, 'system')
    ->dailyAt('23:00')
    ->when($agentQuoteAnulationIsActive);

/**
 * Caduca órdenes de servicio abiertas que superaron su vigencia. Si caducan y en cuántos días se
 * configura en Operaciones → Parámetros de órdenes (apagado, el job no hace nada).
 */
Schedule::job(new ExpireOperationServiceOrders, 'system')->dailyAt('7:30');

/**
 * WhatsApp al paciente de las órdenes de servicio no cubiertas: vence las preguntas SI/NO sin
 * respuesta, retoma envíos perdidos en la cola y envía la siguiente orden de cada teléfono.
 */
Schedule::job(new SweepServiceOrderPatientNotificationsJob, 'system')->everyTenMinutes();

/**
 * Revisa inconsistencias de fechas (emisión, vigencia, avisos, renovaciones) en afiliaciones activas.
 * Después de las renovaciones de las 6:00, para ver los datos del día.
 */
Schedule::job(new ScanAffiliationDateInconsistenciesJob, 'system')->dailyAt('6:45');

/**
 * Busca personas registradas dos veces entre afiliados individuales, corporativos y Nuevos Negocios
 * (Negocios → Afiliaciones → Personas duplicadas). Recalcula antes las claves de identidad.
 */
Schedule::job(new ScanPersonIdentityFindingsJob, 'system')->dailyAt('6:50');

/**
 * Marca tickets helpdesk con SLA vencido.
 */
Schedule::job(new MarkHelpdeskSlaBreachesJob, 'system')->hourly();

/**
 * Dispara notificaciones masivas cuya fecha programada ya venció.
 */
Schedule::job(new DispatchScheduledMassNotifications, 'system')->everyMinute();

/**
 * Marca como fallidos los emails masivos que quedaron "pending" sin job en cola.
 */
Schedule::job(new ReconcileOrphanedMassNotificationEmails, 'system')->everyFiveMinutes();

/**
 * Respaldo completo de la base de datos en .sql (estructura + datos).
 * Envía resumen (y archivo por WhatsApp) a los destinatarios del Centro de notificaciones (database_backup).
 */
Schedule::job(new BackupDatabase, 'system')
    ->dailyAt('2:00')
    ->when($databaseBackupIsActive);

/**
 * Respaldo de Estructura: exportaciones Excel diarias (cola system).
 * Cada job se ejecuta cada 10 minutos desde las 6:00.
 * Notifica a los destinatarios del Centro de notificaciones (structure_backup).
 */
Schedule::job(new ExportIndividualAffiliations, 'system')
    ->dailyAt('6:00')
    ->when($structureBackupIsActive);
Schedule::job(new ExportCorporateAffiliations, 'system')
    ->dailyAt('6:10')
    ->when($structureBackupIsActive);
Schedule::job(new ExportScheduledEntity('agents'), 'system')
    ->dailyAt('6:20')
    ->when($structureBackupIsActive);
Schedule::job(new ExportScheduledEntity('agencies'), 'system')
    ->dailyAt('6:30')
    ->when($structureBackupIsActive);
Schedule::job(new ExportScheduledEntity('natural_providers'), 'system')
    ->dailyAt('6:40')
    ->when($structureBackupIsActive);
Schedule::job(new ExportScheduledEntity('juridical_providers'), 'system')
    ->dailyAt('6:50')
    ->when($structureBackupIsActive);
Schedule::job(new ExportScheduledEntity('collaborators'), 'system')
    ->dailyAt('7:00')
    ->when($structureBackupIsActive);
Schedule::job(new ExportScheduledEntity('doctors'), 'system')
    ->dailyAt('7:10')
    ->when($structureBackupIsActive);

/**
 * Reporte diario de auditorías completas (agencias, agentes, afiliaciones individuales y corporativas).
 * Contabiliza solo los registros con TODOS sus puntos de auditoría verificados y envía el
 * resumen por WhatsApp y correo a los destinatarios del Centro de notificaciones (daily_audit_summary).
 * Se ejecuta todos los días a las 7:00am.
 */
Schedule::job(new SendDailyAuditSummary, 'system')
    ->dailyAt('7:00')
    ->when($dailyAuditSummaryIsActive);

/**
 * Auditoría diaria de identidad paciente ↔ caso/consulta/servicio en telemedicina.
 * No auto-repara: solo detecta divergencias (p. ej. familiar atendido bajo otra ficha).
 */
Schedule::command('telemedicine:audit-patient-case-identity')
    ->dailyAt('6:30')
    ->name('telemedicine-audit-patient-case-identity');

/**
 * Alerta diaria de stock bajo del inventario Diagnomóvil.
 * Revisa productos activos con existencia total menor o igual al umbral
 * (configurable en Parámetros de Inventario) y notifica por WhatsApp y correo
 * a los destinatarios del Centro de notificaciones (operation_inventory_low_stock).
 * Se ejecuta todos los días a las 8:00am mientras haya productos bajo umbral.
 */
Schedule::job(new SendOperationInventoryLowStockAlert, 'system')
    ->dailyAt('8:00')
    ->when($operationInventoryLowStockIsActive);

/**
 * Pedidos a Farmadoc (Operaciones → Inventario Diagnomóvil): cada 5 minutos consulta en el
 * API de Farmadoc el estatus de los pedidos abiertos (solo esos), para avisar pronto de las aceptaciones.
 */
Schedule::job(new RefreshFarmadocOrderStatuses, 'system')
    ->everyFiveMinutes()
    ->when(static fn (): bool => filled(config('services.farmadoc.token')));

/**
 * Pedidos MENE GRANDE (Operaciones → Inventario Diagnomóvil): cada 5 minutos trae de Farmadoc el
 * estado de los pedidos abiertos (traslado creado, en proceso, cancelado…).
 */
Schedule::job(new RefreshFarmadocTransferOrderStatuses, 'system')
    ->everyFiveMinutes()
    ->when(static fn (): bool => filled(config('services.farmadoc.mene_grande_token')));

/**
 * Reporte de proveedores (Operaciones): deja el PDF listo en disco antes de la jornada.
 * El observer de Supplier ya lo regenera al editar un proveedor; esto cubre cambios que no pasan
 * por el modelo (estados, ciudades, clasificaciones o updates masivos). Si nada cambió, no hace nada.
 */
Schedule::job(new RegenerateSupplierReportPdfJob, 'system')->dailyAt('5:30');

/**
 * Base de ubicación por IP del monitor en vivo (DB-IP «IP to City Lite»).
 * DB-IP publica una base nueva al inicio de cada mes; el día 3 ya está disponible.
 * En segundo plano para no frenar el resto del scheduler mientras descarga (~60 MB),
 * y sin solaparse. Si falla, la base anterior sigue en uso.
 */
Schedule::command('live-presence:geoip-update')
    ->monthlyOn(3, '3:30')
    ->name('live-presence-geoip-update')
    ->withoutOverlapping(120)
    ->runInBackground();

/**
 * Vigilante de colas y errores del monitor en vivo: workers sin latido, colas
 * sin nadie que las escuche, atascos, trabajos colgados, ráfagas de fallidos y
 * errores nuevos. Corre en el scheduler, no en la cola, para avisar aunque los
 * workers estén caídos. Los avisos van a «Alertas de colas y errores» del
 * Centro de notificaciones.
 */
Schedule::command('live-presence:watch')
    ->everyMinute()
    ->name('live-presence-watch')
    ->withoutOverlapping(5)
    ->runInBackground()
    ->when(static fn (): bool => (bool) config('live-presence.enabled', true));

/**
 * Notificaciones internas por Telegram: cada 10 minutos vuelve a encolar las
 * entregas que siguen pendientes (job perdido, worker reiniciado). El job es
 * idempotente: encolarlo de más no duplica el mensaje.
 */
Schedule::command('telegram:redispatch-pending')
    ->everyTenMinutes()
    ->name('telegram-redispatch-pending')
    ->withoutOverlapping(10)
    ->when(static fn (): bool => (bool) config('telegram.enabled', true) && filled(config('telegram.bot_token')));

/**
 * Limpieza diaria de trabajos fallidos más viejos que live-presence.queues.prune_failed_days
 * (30 días por defecto; 0 la apaga). Mantiene la tabla liviana para el monitor.
 */
Schedule::command('queue:prune-failed', ['--hours' => max(1, (int) config('live-presence.queues.prune_failed_days', 30)) * 24])
    ->dailyAt('3:15')
    ->name('live-presence-prune-failed')
    ->withoutOverlapping(30)
    ->when(static fn (): bool => (int) config('live-presence.queues.prune_failed_days', 30) > 0);

/**
 * Bitácora del panel de Telemedicina (Operaciones → Bitácora del panel): borra lo
 * que tiene más de 90 días (TelemedicinePanelEvent::RETENTION_DAYS).
 */
Schedule::command('model:prune', ['--model' => [\App\Models\TelemedicinePanelEvent::class]])
    ->dailyAt('3:30')
    ->name('telemedicine-panel-events-prune')
    ->withoutOverlapping(30);

/**
 * Centro de notificaciones → Bitácora: borra los mensajes de más de 90 días
 * (OutboundMessage::RETENTION_DAYS) para que la pantalla siga siendo ligera.
 */
Schedule::command('model:prune', ['--model' => [\App\Models\OutboundMessage::class]])
    ->dailyAt('3:40')
    ->name('outbound-messages-prune')
    ->withoutOverlapping(30);

/**
 * Claves OTP consultables (Negocios → CONFIGURACIÓN → Claves OTP): cada hora borra
 * las que tienen más de 24 horas (SystemOtpCode::RETENTION_HOURS). La pantalla ya
 * oculta las vencidas aunque esta limpieza se atrase.
 */
Schedule::command('model:prune', ['--model' => [\App\Models\SystemOtpCode::class]])
    ->hourly()
    ->name('system-otp-codes-prune')
    ->withoutOverlapping(30);

/**
 * Actividad de usuarios: cada minuto pasa a MySQL el recorrido y el resumen del
 * día acumulados en Redis/caché. En el scheduler (no en la cola) para seguir
 * registrando aunque los workers estén caídos.
 */
Schedule::command('user-activity:flush')
    ->everyMinute()
    ->name('user-activity-flush')
    ->withoutOverlapping(5)
    ->runInBackground()
    ->when(static fn (): bool => (bool) config('live-presence.enabled', true) && (bool) config('live-presence.activity.enabled', true));

/**
 * Retención de Actividad de usuarios: 90 días de recorrido, 12 meses de resumen.
 */
Schedule::command('user-activity:purge')
    ->dailyAt('3:40')
    ->name('user-activity-purge')
    ->withoutOverlapping(60)
    ->runInBackground();

/** Retención de la auditoría de cambios: 24 meses (Administración → Auditoría de cambios). */
Schedule::command('audit:purge-data-changes')
    ->dailyAt('03:15')
    ->withoutOverlapping()
    ->onOneServer();

/**
 * Atención WhatsApp: cada minuto reintenta lo que no salió hace poco y avisa de casos sin tomar,
 * sin respuesta del analista (y al supervisor si siguen así) o con recordatorio vencido.
 * En el scheduler, no en la cola, para que avise aunque los workers estén caídos.
 */
Schedule::command('crm-inbox:watch')
    ->everyMinute()
    ->name('crm-inbox-watch')
    ->withoutOverlapping(5)
    ->runInBackground();

/**
 * Atención WhatsApp · Auditoría: cada cinco minutos completa la bitácora con lo que falte y sella lo
 * pendiente; cada noche verifica la cadena de huellas completa (queda en la auditoría de seguridad).
 */
Schedule::command('crm-inbox:audit')
    ->everyFiveMinutes()
    ->name('crm-inbox-audit')
    ->withoutOverlapping(10)
    ->runInBackground();

Schedule::command('crm-inbox:audit --verificar')
    ->dailyAt('4:20')
    ->name('crm-inbox-audit-verify')
    ->withoutOverlapping(60)
    ->runInBackground();

/**
 * Tasa oficial BCV por fecha (libro de compras y conversiones): el BCV publica por la tarde la tasa
 * del día hábil siguiente. Dos pasadas por si la primera llega antes de la publicación.
 */
Schedule::command('bcv:sync-rates')
    ->twiceDaily(7, 18)
    ->name('bcv-sync-rates')
    ->withoutOverlapping(10)
    ->runInBackground();

/**
 * Atención WhatsApp: borra cada noche los PDF de propuestas calculadas que nunca se enviaron.
 */
Schedule::command('crm-inbox:prune-drafts')
    ->dailyAt('3:50')
    ->name('crm-inbox-prune-drafts')
    ->withoutOverlapping(30)
    ->runInBackground();

/**
 * Atención WhatsApp: borra cada noche los archivos de clientes con más días que el resguardo (180 por defecto).
 * Las copias agregadas a un caso de telemedicina se conservan.
 */
Schedule::command('crm-inbox:prune-attachments')
    ->dailyAt('4:05')
    ->name('crm-inbox-prune-attachments')
    ->withoutOverlapping(60)
    ->runInBackground();
