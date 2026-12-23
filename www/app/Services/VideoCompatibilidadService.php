<?php

namespace App\Services;

/**
 * Genera, en segundo plano, una copia MP4 (H.264/AAC) de los videos que el
 * navegador no puede mostrar (HEVC/H.265, AVI, WMV, FLV antiguos, etc.).
 * El archivo original no se modifica: la copia queda en storage/app/flv_cache.
 */
class VideoCompatibilidadService
{
    /** Segundos sin actividad de ffmpeg tras los que se da por muerta una conversión. */
    private const SEGUNDOS_INACTIVA = 600;

    public static function rutaMp4(int $idAdjunto): string
    {
        return storage_path('app/flv_cache/' . $idAdjunto . '.mp4');
    }

    /**
     * Estado de la copia: 'ready', 'converting', 'error' o 'pending'.
     */
    public static function estado(int $idAdjunto): string
    {
        $mp4 = self::rutaMp4($idAdjunto);
        clearstatcache();

        if (is_file($mp4 . '.lock')) {
            $actividad = max((int) @filemtime($mp4 . '.lock'), (int) @filemtime($mp4 . '.log'));
            return time() - $actividad > self::SEGUNDOS_INACTIVA ? 'error' : 'converting';
        }
        if (is_file($mp4)) {
            return 'ready';
        }
        return is_file($mp4 . '.error') ? 'error' : 'pending';
    }

    /**
     * Inicia la conversión si hace falta y devuelve el estado resultante.
     */
    public static function iniciar(int $idAdjunto, string $origen): string
    {
        $estado = self::estado($idAdjunto);
        if ($estado === 'ready' || $estado === 'converting') {
            return $estado;
        }

        // Un MP4 de solo audio no tiene imagen que recuperar
        if (!self::tieneVideo($origen)) {
            return 'sin_video';
        }

        $mp4 = self::rutaMp4($idAdjunto);
        if (!is_dir(dirname($mp4))) {
            @mkdir(dirname($mp4), 0755, true);
        }
        self::limpiar($idAdjunto); // restos de un intento fallido

        // Creación exclusiva: dos usuarios a la vez no lanzan dos conversiones
        $lock = @fopen($mp4 . '.lock', 'x');
        if ($lock === false) {
            return is_file($mp4 . '.lock') ? 'converting' : 'error';
        }
        fclose($lock);

        $ffmpeg = trim(shell_exec('which ffmpeg 2>/dev/null') ?? '') ?: 'ffmpeg';

        // yuv420p y dimensiones pares: requisitos de H.264 en los navegadores.
        // Se escribe en .tmp y se renombra al final para no servir un MP4 incompleto.
        $script = sprintf(
            'if nice -n 10 %1$s -nostdin -hide_banner -i %2$s -map 0:V:0 -map 0:a:0? -c:v libx264 -preset veryfast -crf 23'
            . ' -pix_fmt yuv420p -vf "scale=trunc(iw/2)*2:trunc(ih/2)*2" -c:a aac -ac 2 -movflags +faststart -f mp4 -y %3$s.tmp'
            . ' && mv -f %3$s.tmp %3$s; then :; else rm -f %3$s.tmp; touch %3$s.error; fi; rm -f %3$s.lock',
            escapeshellarg($ffmpeg),
            escapeshellarg($origen),
            escapeshellarg($mp4)
        );
        // La redirección cubre todo el script: si no, exec() esperaría a que termine
        exec('nohup sh -c ' . escapeshellarg($script) . ' > ' . escapeshellarg($mp4 . '.log') . ' 2>&1 < /dev/null &');

        return 'converting';
    }

    /**
     * Porcentaje convertido según el log de ffmpeg, o null si no se conoce.
     */
    public static function progreso(int $idAdjunto, ?int $duracion): ?int
    {
        $log = self::rutaMp4($idAdjunto) . '.log';
        if (!$duracion || !is_file($log)) {
            return null;
        }
        $final = (string) @file_get_contents($log, false, null, max(0, filesize($log) - 2000));
        if (!preg_match_all('/time=(\d+):(\d+):(\d+)/', $final, $m, PREG_SET_ORDER)) {
            return null;
        }
        [, $h, $min, $s] = end($m);
        return min(99, (int) floor(($h * 3600 + $min * 60 + $s) * 100 / $duracion));
    }

    /**
     * Borra la copia convertida y sus archivos auxiliares.
     */
    public static function limpiar(int $idAdjunto): void
    {
        $mp4 = self::rutaMp4($idAdjunto);
        foreach (['', '.tmp', '.error', '.log', '.lock'] as $sufijo) {
            @unlink($mp4 . $sufijo);
        }
    }

    private static function tieneVideo(string $ruta): bool
    {
        $ffprobe = trim(shell_exec('which ffprobe 2>/dev/null') ?? '') ?: 'ffprobe';
        // "V" excluye las carátulas incrustadas
        $salida = shell_exec(sprintf(
            '%s -v quiet -select_streams V -show_entries stream=codec_name -of csv=p=0 %s 2>/dev/null',
            escapeshellarg($ffprobe),
            escapeshellarg($ruta)
        ));
        return trim($salida ?? '') !== '';
    }
}
