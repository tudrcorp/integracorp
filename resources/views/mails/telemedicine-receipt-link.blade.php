<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Comprobante de entrega</title>
</head>
<body style="margin:0;padding:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:16px;overflow:hidden;">
                    <tr>
                        <td style="background:#052F60;padding:20px 24px;color:#ffffff;font-size:18px;font-weight:bold;">
                            Tu Doctor en Casa · Comprobante de entrega
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:24px;font-size:15px;line-height:1.55;">
                            <p style="margin:0 0 12px;">Hola{{ filled($recipientName) ? ' '.$recipientName : '' }},</p>
                            <p style="margin:0 0 12px;">
                                El <strong>{{ $doctorName }}</strong> le pide cargar la <strong>foto del comprobante de entrega</strong>
                                de los medicamentos de <strong>{{ $patientName }}</strong>:
                            </p>
                            <ul style="margin:0 0 16px;padding-left:20px;">
                                @foreach ($medicines as $medicine)
                                    <li>{{ $medicine }}</li>
                                @endforeach
                            </ul>
                            <p style="margin:0 0 20px;">Abra el link desde su teléfono o tablet, toque <strong>Tomar foto</strong> y envíe. Es un solo paso.</p>
                            <p style="margin:0 0 24px;text-align:center;">
                                <a href="{{ $url }}" style="display:inline-block;background:#2563eb;color:#ffffff;text-decoration:none;font-weight:bold;padding:14px 28px;border-radius:999px;font-size:16px;">
                                    Cargar comprobante
                                </a>
                            </p>
                            <p style="margin:0 0 8px;font-size:13px;color:#475569;">Por seguridad, el link vence el <strong>{{ $expiresAt }}</strong> y solo sirve para este comprobante.</p>
                            <p style="margin:0;font-size:12px;color:#94a3b8;word-break:break-all;">Si el botón no abre, copie este link: {{ $url }}</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
