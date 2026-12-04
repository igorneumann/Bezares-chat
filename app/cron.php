<?php
/** Tareas periódicas: recordatorios automáticos y limpieza de chats antiguos. */
class Cron
{
    /** Sin respuesta del cliente a una pregunta del robot durante este tiempo: el chat se marca como resuelto. */
    const IDLE_MS = 120000;

    /** Se llama desde cron.php y, como respaldo, desde cada sincronización del cliente (máx. 1 vez/min). */
    public static function tick($force = false)
    {
        if (!$force) {
            if (cache_get('cron:lock')) {
                return;
            }
            cache_set('cron:lock', 1, 55);
        }
        self::reminders();
        if (time() - (int) cache_get('cron:cleanup') > 86400) {
            self::cleanup();
        }
    }

    public static function reminders()
    {
        $now = now_ms();

        // 0) El robot le ha preguntado algo (nombre, correo, una pregunta del diagrama…) y el cliente no contesta en 2 minutos.
        //    Antes de cerrar, la AI contesta a lo que escribió (por ejemplo, el contacto de la subsidiaria de su país, que no
        //    necesita su correo). Si la AI no contesta y había una consulta de verdad, queda abierta para una persona; si solo
        //    saludó, se marca como resuelta. Si vuelve a escribir, Core::incoming la reabre.
        //    No se tocan los chats que tiene que contestar el equipo: con una persona, pasados a una persona o con el aviso de 23 h.
        $idle = DB::rows(
            "SELECT c.*, (SELECT MAX(m.created_at) FROM messages m WHERE m.conversation_id = c.id AND m.direction = 'bot' AND m.deleted = 0) AS last_bot
             FROM conversations c WHERE c.is_test = 0 AND c.status = 'open' AND c.onboarding <> 'done' AND c.onboarding <> ''
             AND c.accepted_by = 0 AND c.first_response_at = 0 AND c.last_agent_at = 0 AND c.window_notice_at = 0
             AND c.updated_at > ? HAVING last_bot > c.last_customer_at AND last_bot < ? LIMIT 10", // pocos por vuelta: cada uno puede consultar a la AI
            array($now - 86400000, $now - self::IDLE_MS)
        );
        $ai = Flow::live() && Flow::has_ai() && Assistant::enabled();
        foreach ($idle as $c) {
            $first = trim((string) DB::val("SELECT body FROM messages WHERE conversation_id = ? AND direction = 'in' AND deleted = 0 ORDER BY id LIMIT 1", array($c['id'])));
            Core::note($c['id'], 'El cliente no ha contestado al robot en 2 minutos.');
            $answer = null;
            if ($ai && $first !== '') {
                try {
                    $answer = Assistant::reply($c, false);
                } catch (Throwable $e) {
                    log_error('AI (sin respuesta del cliente): ' . $e->getMessage());
                }
            }
            if ($answer !== null && Core::bot_text($c['id'], $answer)) {
                Core::note($c['id'], '🤖 Contestado por la AI con lo que escribió el cliente (no dio su correo).');
                Core::update($c['id'], array('onboarding' => 'done', 'onboarding_tries' => 0)); // si vuelve a escribir, le atiende una persona
                Core::resolve(Core::conv($c['id']), array('id' => 0, 'name' => 'La AI'), true);
            } elseif ($first !== '' && !Flow::is_greeting($first)) {
                if ($ai && Assistant::$reason !== '') {
                    Core::note($c['id'], '🤖 La AI no ha contestado: ' . mb_substr(Assistant::$reason, 0, 400));
                }
                Core::update($c['id'], array('onboarding' => 'done', 'onboarding_tries' => 0)); // tiene una consulta: la atiende una persona
                Core::note($c['id'], 'Tiene una consulta: queda abierta para una persona.');
            } else {
                Core::resolve($c, array('id' => 0, 'name' => 'El robot'), true);
            }
        }

        // 1) El cliente escribió y nadie contestó en X minutos (solo en horario laboral).
        if (Settings::get('reminder_enabled') && Hours::is_open($now)) {
            $rows = DB::rows(
                "SELECT id, onboarding FROM conversations WHERE is_test = 0 AND status = 'open'
                 AND (onboarding = 'done' OR onboarding LIKE 'q%' OR onboarding LIKE 'f%' OR (onboarding = 'email' AND onboarding_tries >= 2))
                 AND last_customer_at > last_agent_at AND last_customer_at < ? AND last_customer_at > ?
                 AND reminder_sent_at < last_customer_at LIMIT 50",
                array($now - max(1, (int) Settings::get('reminder_minutes')) * 60000, $now - Channels::WINDOW_MS)
            );
            foreach ($rows as $r) {
                Core::update($r['id'], array('reminder_sent_at' => $now, 'accepted_at' => 0, 'accepted_by' => 0)); // vuelve a sonar
                if ($r['onboarding'] === 'done') { // si aún falta el correo, solo se avisa al equipo
                    Core::bot_say($r['id'], 'reminder');
                }
            }
        }

        // Sin respuesta a las X h (23 por defecto) en WhatsApp y Facebook: se avisa de que se contestará por correo (quedan 60 min de margen).
        // Si el diagrama publicado tiene ese aviso para un canal, lo hace él.
        $chans = Flow::live() ? array_values(array_filter(array('whatsapp', 'facebook'), function ($ch) { return !Flow::handles_window(null, $ch); })) : array('whatsapp', 'facebook');
        if (Settings::get('window_notice_enabled') && $chans) {
            $rows = DB::col(
                "SELECT id FROM conversations WHERE is_test = 0 AND status = 'open' AND channel IN ('" . implode("', '", $chans) . "')
                 AND last_customer_at > last_agent_at AND last_customer_at <= ? AND last_customer_at > ?
                 AND window_try_at < last_customer_at LIMIT 50",
                array($now - max(1, min(23, (int) Settings::get('window_hours'))) * 3600000, $now - Channels::WINDOW_MS + 60000)
            );
            foreach ($rows as $id) {
                Core::window_notice((int) $id);
            }
        }

        Core::send_transcripts($now); // transcripción al cliente cuando el chat ha terminado (si está activada)
        Flow::cron($now); // cajas de tiempo del diagrama publicado
        Robot::cron($now); // mensajes por tiempo añadidos en el robot anterior

        // 2) El agente contestó y el cliente no responde en X horas (dentro de la ventana de 24 h de Meta).
        if (Settings::get('followup_enabled')) {
            $rows = DB::rows(
                "SELECT id FROM conversations WHERE is_test = 0 AND status = 'open'
                 AND last_agent_at > last_customer_at AND last_agent_at < ? AND last_customer_at > ?
                 AND followup_sent_at < last_agent_at LIMIT 50",
                array($now - max(1, (int) Settings::get('followup_hours')) * 3600000, $now - Channels::WINDOW_MS + 600000)
            );
            foreach ($rows as $r) {
                Core::update($r['id'], array('followup_sent_at' => $now));
                Core::bot_say($r['id'], 'followup');
            }
        }
    }

    public static function cleanup()
    {
        cache_set('cron:cleanup', time());
        self::housekeeping();
        $months = (int) Settings::get('retention_months');
        if ($months <= 0) {
            return;
        }
        $cutoff = (new DateTimeImmutable('now', tz()))->modify('-' . $months . ' months')->getTimestamp() * 1000;
        for ($i = 0; $i < 20; $i++) {
            $ids = DB::col('SELECT id FROM conversations WHERE updated_at < ? LIMIT 200', array($cutoff));
            if (!$ids) {
                break;
            }
            $in = implode(',', array_map('intval', $ids));
            foreach (DB::col("SELECT media_url FROM messages WHERE conversation_id IN ($in) AND media_url <> ''") as $u) {
                Media::delete_stored($u);
            }
            DB::exec("DELETE FROM messages WHERE conversation_id IN ($in)");
            DB::exec("DELETE FROM conversations WHERE id IN ($in)");
        }
    }

    /** Limpieza técnica diaria: cachés y límites caducados, temporales huérfanos y migración de adjuntos antiguos. */
    public static function housekeeping()
    {
        // Chats de prueba del panel: se borran solos a las 24 h.
        $old = DB::col('SELECT id FROM conversations WHERE is_test = 1 AND created_at < ?', array(now_ms() - 86400000));
        if ($old) {
            $in = implode(',', array_map('intval', $old));
            foreach (DB::col("SELECT media_url FROM messages WHERE conversation_id IN ($in) AND media_url <> ''") as $u) {
                Media::delete_stored($u);
            }
            DB::exec("DELETE FROM messages WHERE conversation_id IN ($in)");
            DB::exec("DELETE FROM conversations WHERE id IN ($in)");
        }
        Signup::cleanup();
        DB::exec('DELETE r FROM robot_sent r LEFT JOIN conversations c ON c.id = r.conversation_id WHERE c.id IS NULL');
        DB::exec('DELETE FROM kv WHERE expires > 0 AND expires < ?', array(time()));
        DB::exec('DELETE FROM rate_limits WHERE window_end < ?', array(time() - 60));
        foreach ((array) glob(BZC_ROOT . '/storage/tmp/dl*') as $f) {
            if (is_file($f) && filemtime($f) < time() - 3600) {
                @unlink($f);
            }
        }
        // Migración de adjuntos antiguos por lotes con cursor: los que fallen no bloquean al resto y se reintentan mañana.
        $cursor = 0;
        for ($i = 0; $i < 100; $i++) {
            list($cursor, $n) = Media::migrate_legacy($cursor);
            if ($n === 0) {
                break;
            }
        }
    }
}
