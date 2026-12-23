{{-- Se incluye dentro de un <script>. Reproduce la copia MP4 (H.264) de los videos que el navegador no puede mostrar. --}}
function iniciarConversionVideo(videoEl, errEl, adjuntoId) {
    var urlConvertir = '{{ route("adjuntos.flv_convertir", "") }}/' + adjuntoId;
    var urlEstado    = '{{ route("adjuntos.flv_estado", "") }}/' + adjuntoId;
    var urlPlay      = '{{ route("adjuntos.flv_play", "") }}/' + adjuntoId;
    var fallos = 0;

    function mostrar(texto, girando) {
        errEl.textContent = texto;
        if (girando) { $(errEl).prepend('<i class="fas fa-spinner fa-spin mr-2"></i>'); }
        errEl.style.display = 'block';
    }

    function procesar(resp) {
        // El visor se cerró o cambió de archivo: la conversión sigue en el servidor
        if (!document.body.contains(videoEl)) { return; }

        if (resp.status === 'ready') {
            reproducirMp4Convertido(videoEl, errEl, urlPlay);
        } else if (resp.status === 'converting') {
            var avance = resp.progreso ? ' (' + resp.progreso + ' %)' : '';
            mostrar('El navegador no puede mostrar el formato de este video. Convirtiendo, espere...' + avance, true);
            setTimeout(consultar, 3000);
        } else if (resp.status === 'sin_video') {
            errEl.style.display = 'none';
        } else {
            mostrar('No se pudo convertir el video para reproducirlo en el navegador.');
        }
    }

    function consultar() {
        $.get(urlEstado).done(function(resp) {
            fallos = 0;
            procesar(resp);
        }).fail(function() {
            if (++fallos < 5) { setTimeout(consultar, 5000); }
            else { mostrar('Se perdió la conexión al consultar la conversión del video. Recargue la página.'); }
        });
    }

    $.ajax({
        url: urlConvertir,
        type: 'POST',
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
    }).done(procesar).fail(function(xhr) {
        mostrar('Error al iniciar la conversión del video (HTTP ' + xhr.status + ').');
    });
}

function reproducirMp4Convertido(videoEl, errEl, urlPlay) {
    // Mientras se convertía se podía ir escuchando el audio: continuar en el mismo punto
    var posicion = videoEl.currentTime || 0;
    var velocidad = videoEl.playbackRate;
    var reproducir = !videoEl.paused || posicion === 0;

    errEl.style.display = 'none';
    videoEl.addEventListener('loadedmetadata', function() {
        if (posicion && !videoEl.ended) { videoEl.currentTime = posicion; }
        videoEl.playbackRate = velocidad;
    }, { once: true });
    videoEl.src = urlPlay;
    videoEl.load();
    if (reproducir) {
        videoEl.play().catch(function() {
            // El navegador puede bloquear autoplay; los controles ya están visibles
        });
    }
}

// Detecta que el navegador no puede mostrar el video y pide la copia convertida.
// Con HEVC suele sonar el audio sin imagen (videoWidth = 0) y no se emite error.
function vigilarVideoNoReproducible(videoEl, errEl, adjuntoId) {
    var pedido = false;
    function convertir() {
        if (pedido) { return; }
        pedido = true;
        iniciarConversionVideo(videoEl, errEl, adjuntoId);
    }
    videoEl.addEventListener('playing', function() {
        if (videoEl.videoWidth === 0) { convertir(); }
    });
    // En captura: el error de <source> no burbujea
    videoEl.addEventListener('error', convertir, true);
    // El error pudo ocurrir antes de este script. Se espera un momento porque un
    // <video> recién insertado también pasa por NETWORK_NO_SOURCE sin haber fallado.
    setTimeout(function() {
        if (videoEl.error || videoEl.networkState === HTMLMediaElement.NETWORK_NO_SOURCE) { convertir(); }
    }, 1500);
}
