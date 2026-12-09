<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Imprimir facturas · IntegraCorp</title>
    <style>
        * { box-sizing: border-box; }
        html, body { margin: 0; height: 100%; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; background: #e2e8f0; color: #0f172a; }
        .bar { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; padding: 12px 16px; background: #052F60; color: #fff; }
        .bar strong { font-size: 15px; }
        .bar span { font-size: 13px; opacity: .85; }
        .bar button { margin-left: auto; border: 0; border-radius: 999px; padding: 10px 20px; font-size: 15px; font-weight: 700; background: #2563eb; color: #fff; cursor: pointer; }
        .bar button:hover { background: #1d4ed8; }
        iframe { display: block; width: 100%; height: calc(100% - 56px); border: 0; background: #fff; }
    </style>
</head>
<body>
    <div class="bar">
        <strong>🖨 {{ $count }} factura(s) × {{ $copies }} copias listas para imprimir</strong>
        <span>La ventana de impresión se abre sola: elija la impresora y pulse «Imprimir». Este documento vence en {{ $ttl }} minutos.</span>
        <button type="button" id="print-now">Imprimir</button>
    </div>
    <iframe id="print-frame" src="{{ $pdfUrl }}" title="Facturas para imprimir"></iframe>
    <script>
        (() => {
            const frame = document.getElementById('print-frame');
            const button = document.getElementById('print-now');
            let printed = false;

            const print = () => {
                try {
                    frame.contentWindow.focus();
                    frame.contentWindow.print();
                    printed = true;
                } catch (error) {
                    // Si el visor del navegador no deja imprimir desde aquí, se abre el PDF solo.
                    window.location.href = frame.src;
                }
            };

            frame.addEventListener('load', () => {
                if (! printed) {
                    setTimeout(print, 400);
                }
            });

            button.addEventListener('click', print);
        })();
    </script>
</body>
</html>
