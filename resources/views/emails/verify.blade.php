<!DOCTYPE html>
<html lang="fr">
<body style="margin:0;background:#faf9f6;font-family:Arial,sans-serif;color:#1a1c1a;">
  <div style="max-width:520px;margin:24px auto;background:#fff;border-radius:12px;padding:28px;">
    <div style="font-size:13px;letter-spacing:.08em;color:#9d3e00;font-weight:700;">JS EUROPE</div>
    <h1 style="font-size:22px;margin:12px 0 8px;">Confirmez votre compte</h1>
    <p>Bonjour {{ $name }},</p>
    <p>Voici votre code de vérification. Il est valable 30 minutes.</p>
    <div style="font-size:32px;letter-spacing:8px;font-weight:700;color:#9d3e00;margin:18px 0;">{{ $code }}</div>
    <p style="font-size:13px;color:#594238;">Si vous n’êtes pas à l’origine de cette demande, ignorez cet email.</p>
  </div>
</body>
</html>
