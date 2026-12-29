/* 29-12 (segunda vuelta de la auditoría): «Ver» en cada contraseña.
   Aquí olvidarla cuesta (hay que volver a mandarle sus documentos), y en
   un móvil se teclea a ciegas. Se vuelve a tapar al enviar. */
document.querySelectorAll('input[type=password]').forEach((c) => {
  const caja = document.createElement('span'); caja.className = 'con-ver';
  c.parentNode.insertBefore(caja, c); caja.appendChild(c);
  const b = document.createElement('button'); b.type = 'button'; b.className = 'ver-clave';
  const pon = (v) => {
    c.type = v ? 'text' : 'password'; b.textContent = v ? 'Tapar' : 'Ver';
    b.setAttribute('aria-label', v ? 'Tapar la contraseña' : 'Ver la contraseña');
  };
  if (!c.hasAttribute('autocapitalize')) c.setAttribute('autocapitalize', 'none');
  c.setAttribute('spellcheck', 'false');
  b.addEventListener('click', () => { pon(c.type === 'password'); c.focus(); });
  if (c.form) c.form.addEventListener('submit', () => pon(false), true);
  document.addEventListener('visibilitychange', () => { if (document.hidden) pon(false); });
  pon(false); caja.appendChild(b);
});
