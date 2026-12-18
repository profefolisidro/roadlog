#!/usr/bin/env python3
"""Genera mrkt/app/index.html a partir del index.html original de Roadlog
(backend/static/index.html) aplicando los cambios de la versión mrkt:

  · Español por defecto (LANGS incluye 'es' primero y pickLang cae en 'es').
  · Se ocultan passkeys (no disponibles en el backend PHP).
  · Se quita la tarjeta de integración EVCC del formulario de vehículo.
  · Integración con preciosGNC: botón ⛽ en la barra, tarjeta «precios de hoy»
    en el panel y ayuda de precio/estación en el formulario de repostaje.

Uso: python3 mrkt/build-front.py   (desde la raíz del repo)
"""
import os
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SRC = os.path.join(ROOT, "backend", "static", "index.html")
DST = os.path.join(ROOT, "mrkt", "app", "index.html")


def rep(s, old, new, n=1):
    c = s.count(old)
    if c != n:
        raise SystemExit(f"marcador encontrado {c} veces (se esperaba {n}): {old[:80]!r}")
    return s.replace(old, new, n)


def main():
    s = open(SRC, encoding="utf-8").read()

    # 1) Idioma: español por defecto
    s = rep(s,
            "const LANGS=['en','de','sk','cs','pl'];",
            "const LANGS=['es','en','de','sk','cs','pl'];")
    s = rep(s,
            "const LANG_NAMES=[['en','English'],['de','Deutsch'],['sk','Slovenčina'],['cs','Čeština'],['pl','Polski']];",
            "const LANG_NAMES=[['es','Español'],['en','English'],['de','Deutsch'],['sk','Slovenčina'],['cs','Čeština'],['pl','Polski']];")
    s = rep(s,
            "const b=(navigator.language||'en').slice(0,2).toLowerCase();return LANGS.includes(b)?b:'en';}",
            "const b=(navigator.language||'en').slice(0,2).toLowerCase();return LANGS.includes(b)?b:'es';}")

    # 2) Passkeys: sin botón de login con passkey ni tarjeta en ajustes
    s = rep(s,
            "    if(window.PublicKeyCredential){const pk=document.getElementById('pk-login');if(pk)pk.style.display='';}\n",
            "    /* passkeys no disponibles en esta instalación (backend PHP) */\n")
    s = rep(s,
            "async function loadPasskeys(){\n  const el=document.getElementById('settings-passkeys');if(!el)return;\n",
            "async function loadPasskeys(){\n  const el=document.getElementById('settings-passkeys');if(!el)return;\n  const _pkCard=el.closest('.card');if(_pkCard)_pkCard.style.display='none';return; /* passkeys no disponibles */\n")

    # 3) Fuera la tarjeta EVCC del formulario de vehículo
    start = s.index("    <div class=\"card\" style=\"cursor:default;margin-top:1rem\">\n    <h2 style=\"margin-bottom:.5rem\">⚡ ${t('EVCC Integration')}</h2>")
    end_marker = "    </div>`;\n    loadEVCCSources();\n"
    end = s.index(end_marker, start) + len(end_marker)
    s = s[:start] + "`;\n" + s[end:]

    # 4) Barra de navegación: botón ⛽ hacia el panel preciosGNC
    s = rep(s,
            "    <span class=\"nav-actions\">\n      <button class=\"icon-btn\" title=\"${esc(t('Theme: {name}',{name:themeLabel()}))}\" onclick=\"toggleTheme()\">${themeIcon()}</button>",
            "    <span class=\"nav-actions\">\n      <button class=\"icon-btn\" title=\"Precios de carburantes (preciosGNC)\" onclick=\"window.open('/preciosgnc/','_blank')\">⛽</button>\n      <button class=\"icon-btn\" title=\"${esc(t('Theme: {name}',{name:themeLabel()}))}\" onclick=\"toggleTheme()\">${themeIcon()}</button>")

    # 5) Panel: tarjeta con los precios de hoy (GNC HAM Crevillente y Gasolina 95 mínima)
    s = rep(s,
            "app.innerHTML=`${navBar('dashboard')}<div class=\"header\"><h1>${t('Dashboard')}</h1>",
            "app.innerHTML=`${navBar('dashboard')}<div id=\"precios-hoy\" class=\"card\" style=\"cursor:default;padding:.7rem 1rem;font-size:.9rem;display:none;margin-bottom:1rem\"></div><div class=\"header\"><h1>${t('Dashboard')}</h1>")
    s = rep(s,
            "    loadDueSoon();loadDashExtras(range);\n",
            "    loadDueSoon();loadDashExtras(range);loadPreciosHoy();\n")

    # 6) Formulario de repostaje: ayuda de precio con preciosGNC
    s = rep(s,
            "    <div class=\"calc-hints\" id=\"calc-hints\"></div>\n",
            "    <div class=\"calc-hints\" id=\"calc-hints\"></div>\n    <div id=\"precios-gnc-hint\" class=\"prefill-hint\" style=\"display:none;margin:-.4rem 0 .8rem 0;font-style:normal\"></div>\n")
    s = rep(s,
            "    renderAttGrid('att-grid',null,null);calcTotal();\n",
            "    renderAttGrid('att-grid',null,null);calcTotal();loadPreciosHintFillup(vehicle.fuelType);\n")

    # 7) Funciones JS de integración con preciosGNC
    pgnc_js = r"""// ─── preciosGNC: precios de carburantes de Alicante (panel /preciosgnc/) ───
let _preciosGNC=null,_preciosGNCProm=null;
async function cargarPreciosGNC(){
  if(_preciosGNC)return _preciosGNC;
  if(!_preciosGNCProm){
    _preciosGNCProm=fetch('/api/preciosgnc',{headers:{'Authorization':'Bearer '+token}}).then(r=>r.ok?r.json():null).then(d=>{_preciosGNC=d;return d}).catch(()=>null);
  }
  return _preciosGNCProm;
}
function pgncUsarPrecio(precio,estacion){
  const pr=document.getElementById('f_price');if(pr){pr.value=String(precio).replace('.',',');pr.dataset.manual='1';}
  const st=document.getElementById('f_station');if(st&&estacion)st.value=estacion;
  if(typeof calcTotal==='function')calcTotal();
}
function pgncBtn(precio,estacion){
  const js_=String(estacion||'').replace(/\\/g,'\\\\').replace(/'/g,"\\'");
  return '<a href="#" style="color:var(--accent);text-decoration:underline;font-weight:600" onclick="event.preventDefault();pgncUsarPrecio('+Number(precio)+',\''+js_+'\')">usar</a>';
}
async function loadPreciosHintFillup(fuelType){
  const el=document.getElementById('precios-gnc-hint');if(!el)return;
  const d=await cargarPreciosGNC();if(!el||!d)return;
  const partes=[];
  if(fuelType==='CNG'){
    const gnc=d.gnc||[];
    if(d.hamCrevillente){const h=d.hamCrevillente;partes.push('⛽ GNC HAM Crevillente hoy: <strong>'+esc(h.precioTexto)+' €/kg</strong> '+pgncBtn(h.precio,'HAM Crevillente'));}
    if(gnc.length){const b=gnc[0];partes.push('más barato: '+esc(b.rotulo)+' '+esc(b.localidad)+' <strong>'+esc(b.precioTexto)+' €/kg</strong> '+pgncBtn(b.precio,b.rotulo+' '+b.localidad));}
  } else if(fuelType!=='Electric'){
    const m=d.gasolina95Min;
    if(m){partes.push('⛽ Gasolina 95 mín. provincia: <strong>'+esc(m.precioTexto)+' €/L</strong> ('+esc(m.rotulo)+', '+esc(m.localidad)+') '+pgncBtn(m.precio,m.rotulo+' '+m.localidad));}
  }
  if(!partes.length)return;
  const da=(d.datosActualizados||{}).gas95||(d.datosActualizados||{}).gnc||'';
  el.innerHTML=partes.join(' · ')+(da?' <span style="color:var(--muted)">· preciosGNC '+esc(String(da))+'</span>':'');
  el.style.display='';
}
async function loadPreciosHoy(){
  const el=document.getElementById('precios-hoy');if(!el)return;
  const d=await cargarPreciosGNC();if(!d)return;
  const partes=[];
  if(d.hamCrevillente){partes.push('⛽ GNC HAM Crevillente: <strong>'+esc(d.hamCrevillente.precioTexto)+' €/kg</strong>');}
  else if((d.gnc||[]).length){const b=d.gnc[0];partes.push('⛽ GNC más barato: <strong>'+esc(b.precioTexto)+' €/kg</strong> ('+esc(b.rotulo)+', '+esc(b.localidad)+')');}
  if(d.gasolina95Min){partes.push('Gasolina 95 mín.: <strong>'+esc(d.gasolina95Min.precioTexto)+' €/L</strong>');}
  if(!partes.length)return;
  el.innerHTML=partes.join(' · ')+' · <a href="/preciosgnc/" target="_blank" style="color:var(--accent);text-decoration:underline">ver panel de precios →</a>';
  el.style.display='';
}
function logout(){"""
    s = rep(s, "function logout(){", pgnc_js)

    # 8) La app funciona igual en la raíz que en una subcarpeta (/roadlog/):
    #    BASE = '/' o '/roadlog/' y todas las rutas propias pasan por BASE.
    s = rep(s,
            "let token=localStorage.getItem('roadlog_token');\n",
            "let token=localStorage.getItem('roadlog_token');\n// Ruta base de la app: '/' en la raíz del dominio o '/roadlog/' en subcarpeta.\nconst BASE=location.pathname.replace(/[^/]*$/,'');\n")
    for a, b in [
        ('href="/favicon.png"', 'href="favicon.png"'),
        ('href="/manifest.webmanifest"', 'href="manifest.webmanifest"'),
        ('href="/apple-touch-icon.png"', 'href="apple-touch-icon.png"'),
        ('src="/icon-192.png"', 'src="icon-192.png"'),
    ]:
        if a not in s:
            raise SystemExit(f"no encontrado: {a}")
        s = s.replace(a, b)
    s = rep(s, "fetch('/api", "fetch(BASE+'api", 7)
    s = rep(s, "fetch(`/api/", "fetch(BASE+`api/", 2)
    s = rep(s, "fetch('/lang/'+code+'.json'", "fetch(BASE+'lang/'+code+'.json'", 1)
    s = rep(s,
            "history.pushState({page:state.page,vehicleId:state.vehicleId},'','/')",
            "history.pushState({page:state.page,vehicleId:state.vehicleId},'',BASE)", 1)
    s = rep(s, "navigator.serviceWorker.register('/sw.js')", "navigator.serviceWorker.register(BASE+'sw.js')", 1)

    open(DST, "w", encoding="utf-8").write(s)
    print(f"escrito {DST} ({len(s)} bytes)")


if __name__ == "__main__":
    main()
