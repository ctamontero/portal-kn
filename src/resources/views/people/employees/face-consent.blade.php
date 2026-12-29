<!doctype html>
<html lang="es"><head><meta charset="utf-8"><title>Consentimiento · Acceso facial · {{ $employee->fullName() }}</title>
<style>body{font-family:Arial,sans-serif;max-width:720px;margin:30px auto;font-size:14px;line-height:1.5;color:#111}h1{font-size:18px}.f{margin-top:46px;display:flex;justify-content:space-between;gap:30px}.f div{flex:1;border-top:1px solid #000;padding-top:4px;font-size:12px}@media print{button{display:none}}</style></head>
<body>
<button onclick="print()">Imprimir</button>
<p><img src="{{ asset('img/logo-liven.png') }}" alt="Soluciones Liven" style="height:46px"></p>
<h1>Consentimiento para el uso del rostro como medio de acceso</h1>
<p>Yo, <b>{{ $employee->fullName() }}</b>{{ $employee->document_number ? ', cédula '.$employee->formattedDocument() : '' }}, empleado(a) de
<b>Soluciones Liven, S.R.L.</b> (Kamsys Network), autorizo a la empresa a tomar fotos de mi rostro y a guardar una huella numérica derivada de ellas
con el <b>único fin</b> de identificarme al entrar al Portal KN y a la app Kamsys Agents.</p>
<ul>
    <li>Las fotos y la huella se guardan cifradas en el servidor interno de la empresa; no se comparten con terceros ni se usan para otro fin.</li>
    <li>El acceso facial es una opción de comodidad: siempre puedo entrar con mi contraseña.</li>
    <li>Puedo retirar este consentimiento en cualquier momento; entonces la empresa borrará mis fotos y mi huella facial.</li>
    <li>Al terminar mi relación laboral, las fotos y la huella se borran.</li>
</ul>
<p>Firmo en conformidad, conforme a la Ley n.º 172-13 sobre protección de datos personales.</p>
<p>Fecha: ____ / ____ / ________</p>
<div class="f"><div>Firma del empleado(a)</div><div>Por la empresa (nombre y firma)</div></div>
</body></html>
