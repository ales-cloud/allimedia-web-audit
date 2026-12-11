Allimedia Web Audit

@if($purpose === 'erasure')
Pro potvrzení žádosti o odstranění kontaktů a odvolání marketingového souhlasu otevřete odkaz a potvrďte výmaz:
@else
Pro zpřístupnění úplného reportu otevřete odkaz a potvrďte ověření e-mailu:
@endif

{{ $verificationUrl }}

Odkaz je jednorázový a platí 30 minut. Samotné otevření odkazu nic nepotvrzuje.
Pokud jste žádost neposlali, zprávu ignorujte. Ověření e-mailu není marketingový souhlas.
Případný marketingový souhlas vyžaduje samostatné dobrovolné potvrzení příjemcem.

Vývojové prostředí: tato zpráva je určená pouze lokálnímu Mailpitu.
