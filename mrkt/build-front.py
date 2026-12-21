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
            "app.innerHTML=`${navBar('dashboard')}<div id=\"precios-hoy\" class=\"card\" style=\"cursor:default;display:none;margin-bottom:1rem;padding:0;overflow:hidden\"></div><div class=\"header\"><h1>${t('Dashboard')}</h1>")
    s = rep(s,
            "    loadDueSoon();loadDashExtras(range);\n",
            "    loadDueSoon();loadDashExtras(range);loadPreciosHoy();\n")

    # 6) Formulario de repostaje: ayuda de precio con preciosGNC + botón CERCA DE MÍ
    s = rep(s,
            "    <div class=\"calc-hints\" id=\"calc-hints\"></div>\n",
            "    <div class=\"calc-hints\" id=\"calc-hints\"></div>\n    <div id=\"precios-gnc-hint\" class=\"prefill-hint\" style=\"display:none;margin:-.4rem 0 .8rem 0;font-style:normal\"></div>\n")
    s = rep(s,
            "    renderAttGrid('att-grid',null,null);calcTotal();\n",
            "    renderAttGrid('att-grid',null,null);calcTotal();loadPreciosHintFillup(vehicle.fuelType);\n")
    s = rep(s,
            "    <div class=\"form-group\"><label>${t('Total cost')}</label>",
            "    ${vehicle.fuelType==='Electric'?'':'<div id=\"gaso-cerca-wrap\" style=\"margin:-.4rem 0 .9rem 0\"><button type=\"button\" class=\"btn btn-sm\" id=\"gaso-cerca-btn\" data-fuel=\"'+vehicle.fuelType+'\" onclick=\"gasoCercaDeMi()\" style=\"background:var(--accent);color:#fff\">📍 CERCA DE MÍ</button><div id=\"gaso-cerca\" style=\"display:none;margin-top:.6rem\"></div></div>'}\n"
            "    <div class=\"form-group\"><label>${t('Total cost')}</label>", 1)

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
  const gnc=d.hamCrevillente||((d.gnc||[])[0]||null);
  const gLabel=d.hamCrevillente?'GNC · HAM Crevillente':'GNC · más barato';
  const e=d.gasolina95Elche||d.gasolina95Min||null;
  const eLabel=d.gasolina95Elche?'Gasolina 95 · Elche':'Gasolina 95 · mín. provincia';
  if(!gnc&&!e)return;
  const item=(label,val,unit,sub)=>'<div style="display:flex;flex-direction:column;gap:1px;min-width:0"><span style="font-size:.7rem;color:var(--muted);font-weight:600;letter-spacing:.04em;text-transform:uppercase;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">'+esc(label)+'</span><span style="font-size:1.12rem;font-weight:700;line-height:1.2;white-space:nowrap">'+esc(val)+' <span style="font-size:.78rem;font-weight:500;color:var(--muted)">'+unit+'</span></span>'+(sub?'<span style="font-size:.72rem;color:var(--muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis">'+esc(sub)+'</span>':'')+'</div>';
  const gSub=d.hamCrevillente?'':((gnc.rotulo||'')+(gnc.localidad?' · '+gnc.localidad:''));
  el.innerHTML='<a href="/preciosgnc/" target="_blank" rel="noopener" title="Abrir página de precios GNC" style="display:flex;align-items:stretch;width:100%;text-decoration:none;color:inherit">'
    +'<span style="display:flex;align-items:center;justify-content:center;width:68px;flex:0 0 68px;background:var(--accent);color:#fff;font-size:2rem;line-height:1">⛽</span>'
    +'<div style="display:flex;flex-wrap:wrap;align-items:center;gap:.35rem 1.8rem;padding:.65rem 1rem;flex:1;min-width:0">'
    +(gnc?item(gLabel,gnc.precioTexto,'€/kg',gSub):'')
    +(e?item(eLabel,e.precioTexto,'€/L',e.rotulo||''):'')
    +'</div></a>';
  el.style.cssText='cursor:pointer;display:flex;align-items:stretch;padding:0;overflow:hidden;margin-bottom:1rem;min-height:64px';
}
// ─── Gasolineras cercanas (API del Ministerio; provincia de Alicante) ───
let _gasoCerca=null,_gasoUltimaUbi=null,_gasoUltimoFuel='';
function gasoFuelActual(){
  const bf=document.getElementById('f_fuel_type');
  if(bf&&bf.value)return bf.value==='CNG'?'CNG':'Petrol';
  const ph=document.getElementById('f_phev_type');
  if(ph&&ph.value==='electric')return '';
  const btn=document.getElementById('gaso-cerca-btn');
  const ft=btn?btn.dataset.fuel:'';
  if(ft==='Bifuel')return 'CNG';
  if(ft==='Hybrid'||ft==='Plugin Hybrid')return 'Petrol';
  return ft||'Petrol';
}
function gasoUnidad(){return gasoFuelActual()==='CNG'?'kg':(volUnit||'L');}
function gasoDistancia(km){
  if(km<1)return Math.round(km*1000)+' m';
  return (Math.round(km*10)/10).toFixed(1).replace('.',',')+' km';
}
function gasoNombre(g){
  const rot=(g.rotulo||'').trim();
  const mun=(g.municipio||g.localidad||'').trim();
  return (rot?rot+' ':'')+(mun||g.direccion||('Gasolinera '+g.ideess));
}
function gasoFuelLabel(f){return f==='CNG'?'GNC':f==='Diesel'?'Diésel':f==='LPG'?'GLP':'Gasolina 95';}
function gasoCercaDeMi(){
  const box=document.getElementById('gaso-cerca'),btn=document.getElementById('gaso-cerca-btn');
  if(!box||!btn)return;
  const fuel=gasoFuelActual();
  if(!fuel){box.style.display='';box.innerHTML='<div class="gaso-nota">Modo eléctrico: no hay precio de carburante que cargar.</div>';return;}
  if(!navigator.geolocation){box.style.display='';box.innerHTML='<div class="gaso-nota">Este navegador no permite geolocalización.</div>';return;}
  btn.disabled=true;btn.textContent='📍 Localizando…';
  box.style.display='';box.innerHTML='<div class="gaso-nota">Obteniendo tu ubicación…</div>';
  navigator.geolocation.getCurrentPosition(async pos=>{
    _gasoUltimaUbi={lat:pos.coords.latitude,lon:pos.coords.longitude};
    await gasoBuscarCercanas(fuel);
  },err=>{
    btn.disabled=false;btn.textContent='📍 CERCA DE MÍ';
    const msg=(err&&err.code===1)?'Permiso de ubicación denegado. Actívalo en el navegador para buscar gasolineras cercanas.':'No se pudo obtener la ubicación ('+((err&&err.message)||'error')+').';
    box.innerHTML='<div class="gaso-nota">'+esc(msg)+'</div>';
  },{enableHighAccuracy:true,timeout:15000,maximumAge:60000});
}
async function gasoBuscarCercanas(fuel){
  const box=document.getElementById('gaso-cerca'),btn=document.getElementById('gaso-cerca-btn');
  try{
    if(!_gasoUltimaUbi)return;
    const d=await api(`/gasolineras/cercanas?lat=${_gasoUltimaUbi.lat}&lon=${_gasoUltimaUbi.lon}&fuel=${encodeURIComponent(fuel)}&limit=8`);
    _gasoCerca=d;_gasoUltimoFuel=fuel;
    gasoPintarCercanas();
  }catch(e){
    if(box)box.innerHTML='<div class="gaso-nota">No se pudieron cargar las gasolineras: '+esc(e.message||e)+'</div>';
  }finally{
    if(btn){btn.disabled=false;btn.textContent='📍 CERCA DE MÍ';}
  }
}
function gasoPintarCercanas(){
  const box=document.getElementById('gaso-cerca');if(!box||!_gasoCerca)return;
  const d=_gasoCerca,est=d.estaciones||[],u=gasoUnidad();
  let html='<div class="gaso-head"><span>'+est.length+' más cercanas'+(d.total!=null?' de '+d.total:'')+' · '+esc(gasoFuelLabel(d.fuel))+'</span>'+(d.fecha?'<span class="gaso-fecha">Ministerio · '+esc(String(d.fecha))+'</span>':'')+'</div>';
  if(!est.length){html+='<div class="gaso-nota">No hay gasolineras con '+esc(gasoFuelLabel(d.fuel))+' en la provincia.</div>';}
  else{
    html+='<div class="gaso-list">'+est.map((g,i)=>{
      const p=(g.precio!=null?g.precioTexto:'—')+' €/'+u;
      return '<button type="button" class="gaso-item" data-i="'+i+'" onclick="gasoElegir('+i+')">'
        +'<span class="gaso-dist">'+esc(gasoDistancia(g.distancia))+'</span>'
        +'<span class="gaso-info"><strong>'+esc(gasoNombre(g))+'</strong><small>'+esc(g.direccion||'')+(g.localidad?' · '+esc(g.localidad):'')+'</small></span>'
        +'<span class="gaso-precio">'+esc(p)+'</span></button>';
    }).join('')+'</div>';
  }
  html+='<div class="gaso-foot"><button type="button" class="gaso-link" onclick="gasoActualizarDatos()">↻ Actualizar precios del Ministerio</button><span id="gaso-sel-estado"></span></div>';
  box.innerHTML=html;
  box.style.display='';
}
function gasoElegir(i){
  const g=_gasoCerca&&(_gasoCerca.estaciones||[])[i];if(!g)return;
  const name=gasoNombre(g);
  const st=document.getElementById('f_station');if(st)st.value=name;
  const pr=document.getElementById('f_price');
  if(pr&&g.precio!=null){pr.value=String(g.precioTexto||g.precio).replace('.',',');pr.dataset.manual='1';if(typeof calcTotal==='function')calcTotal();}
  const box=document.getElementById('gaso-cerca');
  if(box)box.querySelectorAll('.gaso-item').forEach(el=>el.classList.toggle('sel',+el.dataset.i===i));
  gasoAsegurarEstacion(name,g);
}
async function gasoAsegurarEstacion(name,g){
  const estado=()=>document.getElementById('gaso-sel-estado');
  try{
    const v=await api(`/vehicles/${state.vehicleId}`);if(!v)return;
    if(!stationsLoaded||!stationsList){stationsList=await api(`/stations?fuelType=${encodeURIComponent(v.fuelType)}`)||[];stationsLoaded=true;}
    let ex=stationsList.find(s=>(s.name||'').toLowerCase()===name.toLowerCase());
    // También reconocemos una estación ya guardada si su nombre lleva el IDEESS (p. ej. «Ham Crevillente 14864»).
    if(!ex&&g&&g.ideess)ex=stationsList.find(s=>String(s.name||'').includes(String(g.ideess)));
    if(ex){
      const st=document.getElementById('f_station');if(st)st.value=ex.name;
      if(estado())estado().textContent='✓ '+ex.name+' ya estaba en tus gasolineras';
      return;
    }
    const saved=await api('/stations',{method:'POST',body:JSON.stringify({name:name,fuelType:v.fuelType})});
    stationsList.push(saved);
    if(estado())estado().textContent='✓ '+name+' añadida a tus gasolineras';
  }catch(e){
    if(estado())estado().textContent='No se pudo guardar la gasolinera: '+(e.message||e);
  }
}
async function gasoActualizarDatos(){
  const box=document.getElementById('gaso-cerca');if(!box)return;
  const est=box.querySelector('#gaso-sel-estado');
  if(est)est.textContent='Actualizando desde el Ministerio…';
  try{
    const r=await api('/gasolineras/actualizar',{method:'POST'});
    if(r&&r.ok)await gasoBuscarCercanas(_gasoUltimoFuel||gasoFuelActual());
  }catch(e){
    if(est)est.textContent='No se pudo actualizar: '+(e.message||e);
  }
}
function gasoRefrescarSiAbierta(){
  const box=document.getElementById('gaso-cerca');
  if(!box||box.style.display==='none'||!_gasoUltimaUbi)return;
  const f=gasoFuelActual();
  if(f&&f!==_gasoUltimoFuel)gasoBuscarCercanas(f);
}
function logout(){"""
    s = rep(s, "function logout(){", pgnc_js)

    # 7-bis) Bi-fuel (p. ej. GNC + Gasolina 95): cada repostaje guarda su combustible.
    #        Tipo de vehículo nuevo: 'Bifuel' (principal GNC, secundario Gasolina 95).
    s = rep(s, "['Petrol','Diesel','LPG','CNG','Electric','Hybrid','Plugin Hybrid']",
            "['Petrol','Diesel','LPG','CNG','Bifuel','Electric','Hybrid','Plugin Hybrid']", 2)

    helpers = r"""// ─── Bi-fuel (GNC + Gasolina 95): helpers ───
function isBifuel(v){return !!v&&v.fuelType==='Bifuel';}
function vehicleFuels(v){return isBifuel(v)?['CNG','Petrol']:[(v&&v.fuelType)||'Petrol'];}
function fillFuel(f,v){return (f&&f.fuelType)||(isBifuel(v)?'CNG':((v&&v.fuelType)||''));}
function fillUnit(f,v){return fuelUnit(fillFuel(f,v));}
function bfCtx(type){
  const c=state.fuCtx||{};
  const fl=(c.fillups||[]).filter(f=>f.pricePerUnit>0&&fillFuel(f,{fuelType:'Bifuel'})===type);
  c.lastPrice=fl.length?fl[0].pricePerUnit:null;
  const bf=c.stats&&Array.isArray(c.stats.byFuel)?c.stats.byFuel.find(b=>b.fuelType===type):null;
  c.avg=bf&&bf.avgConsumption?bf.avgConsumption:0;
}
function setBifuelFuel(type,initial){
  state.bfFuel=type;
  const hid=document.getElementById('f_fuel_type');if(hid)hid.value=type;
  const bc=document.getElementById('bf_cng'),bp=document.getElementById('bf_petrol');
  if(bc&&bp){bc.className='btn btn-sm'+(type==='CNG'?' btn-primary':'');bc.style.background=type==='CNG'?'':'var(--border)';bp.className='btn btn-sm'+(type==='Petrol'?' btn-primary':'');bp.style.background=type==='Petrol'?'':'var(--border)';}
  const u=fuelUnit(type);
  const fu=document.getElementById('f_fuel');const fuu=document.getElementById('f_fuel_unit');
  if(fu){fu.placeholder=u.amountLabel;if(fuu)fuu.textContent=u.unit;}
  const pr=document.getElementById('f_price');const pu=document.getElementById('f_price_unit');
  if(pr){pr.placeholder=t('e.g. {n}',{n:u.pricePlaceholder});const lab=pr.closest('.form-group').querySelector('label');if(lab)lab.textContent=t('Price per {unit}',{unit:u.unit});if(pu)pu.textContent=curr+'/'+u.unit;
    if(!pr.dataset.manual||initial){const l=(state.fuCtx&&state.fuCtx.fillups||[]).filter(f=>f.pricePerUnit>0&&fillFuel(f,{fuelType:'Bifuel'})===type);pr.value=l.length?l[0].pricePerUnit:'';}}
  const fb=document.getElementById('f_full_btn');if(fb){const lab=fb.closest('.form-group')?fb.closest('.form-group').querySelector('label'):null;if(lab)lab.textContent=u.fullLabel;}
  if(state.fuCtx)bfCtx(type);
  if(!initial){if(typeof calcTotal==='function')calcTotal();if(typeof loadPreciosHintFillup==='function')loadPreciosHintFillup(type);if(typeof gasoRefrescarSiAbierta==='function')gasoRefrescarSiAbierta();}
}
function efFuelChange(){
  const sel=document.getElementById('ef_fuel_type');if(!sel)return;
  const u=fuelUnit(sel.value);
  const a=document.getElementById('ef_amt_lbl'),p2=document.getElementById('ef_pr_lbl');
  if(a)a.textContent=t('Amount ({unit})',{unit:u.unit});
  if(p2)p2.textContent=t('Price per {unit} ({currency})',{unit:u.unit,currency:curr});
}
"""
    s = rep(s, "function fuelUnit(fuelType,subType){\n",
            helpers + "function fuelUnit(fuelType,subType){\n  if(fuelType==='Bifuel')return fuelUnit('CNG',subType);\n", 1)

    # Detalle del vehículo: consumo por combustible, gráficas por combustible, fila con unidad correcta
    s = rep(s,
        "      <div class=\"stat-card\"><span class=\"sic o\">${icon('gauge')}</span><div><div class=\"value\">${s.avgConsumption?s.avgConsumption.toFixed(1):'—'}</div><div class=\"label\">${u.consumption}</div></div></div>\n",
        "      ${isBifuel(vehicle)?vehicleFuels(vehicle).map(ft=>{const bf=(s.byFuel||[]).find(x=>x.fuelType===ft)||{};return '<div class=\"stat-card\"><span class=\"sic o\">'+icon('gauge')+'</span><div><div class=\"value\">'+(bf.avgConsumption?bf.avgConsumption.toFixed(1):'—')+'</div><div class=\"label\">'+esc(t(ft))+' · '+fuelUnit(ft).consumption+'</div></div></div>';}).join(''):`<div class=\"stat-card\"><span class=\"sic o\">${icon('gauge')}</span><div><div class=\"value\">${s.avgConsumption?s.avgConsumption.toFixed(1):'—'}</div><div class=\"label\">${u.consumption}</div></div></div>`}\n", 1)

    old_charts = "    ${consumption.length>1?`<div class=\"chart-card\"><div class=\"chart-head\"><h3>${t('Consumption ({unit})',{unit:u.consumption})}</h3></div>${bucketChart(consumption,'consumption','avg','#10b981',v=>v.toFixed(1),cFrom,cTo,vDaily)}</div>`:''}\n    ${chartData.length>1?`<div class=\"chart-card\"><div class=\"chart-head\"><h3>${t('Price Trend ({unit})',{unit:curr+'/'+u.unit})}</h3></div>${bucketChart(chartData,'pricePerUnit','avg','#f59e0b',v=>money(v,2),cFrom,cTo,vDaily)}</div>`:''}\n"
    new_charts = "    ${isBifuel(vehicle)?vehicleFuels(vehicle).map(ft=>{const uu=fuelUnit(ft);const cd=chartData.filter(p=>fillFuel(p,vehicle)===ft);const cs=cd.filter(p=>p.consumption>0);return (cs.length>1?`<div class=\"chart-card\"><div class=\"chart-head\"><h3>${esc(t(ft))} · ${t('Consumption ({unit})',{unit:uu.consumption})}</h3></div>${bucketChart(cs,'consumption','avg',ft==='CNG'?'#10b981':'#3b82f6',v=>v.toFixed(1),cFrom,cTo,vDaily)}</div>`:'')+(cd.length>1?`<div class=\"chart-card\"><div class=\"chart-head\"><h3>${esc(t(ft))} · ${t('Price Trend ({unit})',{unit:curr+'/'+uu.unit})}</h3></div>${bucketChart(cd,'pricePerUnit','avg','#f59e0b',v=>money(v,2),cFrom,cTo,vDaily)}</div>`:'');}).join(''):`${consumption.length>1?`<div class=\"chart-card\"><div class=\"chart-head\"><h3>${t('Consumption ({unit})',{unit:u.consumption})}</h3></div>${bucketChart(consumption,'consumption','avg','#10b981',v=>v.toFixed(1),cFrom,cTo,vDaily)}</div>`:''}${chartData.length>1?`<div class=\"chart-card\"><div class=\"chart-head\"><h3>${t('Price Trend ({unit})',{unit:curr+'/'+u.unit})}</h3></div>${bucketChart(chartData,'pricePerUnit','avg','#f59e0b',v=>money(v,2),cFrom,cTo,vDaily)}</div>`:''}`}\n"
    s = rep(s, old_charts, new_charts, 1)

    s = rep(s,
        "${f.odometer.toFixed(0)} ${distUnit} · ${f.fuelAmount.toFixed(1)} ${u.unit} @ ${money(f.pricePerUnit,3)} · ${esc(f.station||'—')}",
        "${f.odometer.toFixed(0)} ${distUnit} · ${isBifuel(vehicle)?esc(t(fillFuel(f,vehicle)))+' ':''}${f.fuelAmount.toFixed(1)} ${fillUnit(f,vehicle).unit} @ ${money(f.pricePerUnit,3)} · ${esc(f.station||'—')}", 1)

    # Formulario de nuevo repostaje: selector de combustible y contexto por combustible
    s = rep(s,
        "    state.fuCtx={phev:vehicle.fuelType==='Plugin Hybrid',lastPrice:null,avg:0};\n    try{const [fl,st]=await Promise.all([api(`/vehicles/${state.vehicleId}/fillups`),api(`/vehicles/${state.vehicleId}/stats`)]);const last=(fl||[]).find(f=>f.pricePerUnit>0);if(last)state.fuCtx.lastPrice=last.pricePerUnit;state.fuCtx.avg=(st&&st.avgConsumption)||0;}catch(e){}\n",
        "    state.fuCtx={phev:vehicle.fuelType==='Plugin Hybrid',bifuel:isBifuel(vehicle),lastPrice:null,avg:0,fillups:[],stats:null};\n    if(!state.bfFuel)state.bfFuel='CNG';\n    try{const [fl,st]=await Promise.all([api(`/vehicles/${state.vehicleId}/fillups`),api(`/vehicles/${state.vehicleId}/stats`)]);state.fuCtx.fillups=fl||[];state.fuCtx.stats=st;const last=(fl||[]).find(f=>f.pricePerUnit>0);if(last)state.fuCtx.lastPrice=last.pricePerUnit;state.fuCtx.avg=(st&&st.avgConsumption)||0;if(state.fuCtx.bifuel)bfCtx(state.bfFuel);}catch(e){}\n", 1)

    phev_line = "    ${vehicle.fuelType==='Plugin Hybrid'?'<div class=\"form-group\"><label>'+t('Type')+'</label><div style=\"display:flex;gap:.5rem\"><button type=\"button\" class=\"btn btn-sm btn-primary\" id=\"phev_fuel\" onclick=\"switchPHEV(\\'fuel\\')\">⛽ '+t('Fuel')+'</button><button type=\"button\" class=\"btn btn-sm\" style=\"background:var(--border)\" id=\"phev_elec\" onclick=\"switchPHEV(\\'electric\\')\">⚡ '+t('Electric')+'</button></div><input type=\"hidden\" id=\"f_phev_type\" value=\"fuel\"></div>':''}\n"
    bf_line = "    ${isBifuel(vehicle)?'<div class=\"form-group\"><label>'+t('Fuel Type')+'</label><div style=\"display:flex;gap:.5rem\" id=\"bf_sel\"><button type=\"button\" class=\"btn btn-sm btn-primary\" id=\"bf_cng\" onclick=\"setBifuelFuel(\\'CNG\\')\">'+t('CNG')+' ('+fuelUnit('CNG').unit+')</button><button type=\"button\" class=\"btn btn-sm\" style=\"background:var(--border)\" id=\"bf_petrol\" onclick=\"setBifuelFuel(\\'Petrol\\')\">'+t('Petrol')+' ('+fuelUnit('Petrol').unit+')</button></div><input type=\"hidden\" id=\"f_fuel_type\" value=\"'+state.bfFuel+'\"></div>':''}\n"
    s = rep(s, phev_line, phev_line + bf_line, 1)

    s = rep(s,
        "    renderAttGrid('att-grid',null,null);calcTotal();loadPreciosHintFillup(vehicle.fuelType);\n",
        "    renderAttGrid('att-grid',null,null);if(isBifuel(vehicle)){setBifuelFuel(state.bfFuel,true);}calcTotal();loadPreciosHintFillup(isBifuel(vehicle)?state.bfFuel:vehicle.fuelType);\n", 1)

    # Payload de nuevo repostaje
    s = rep(s,
        "body:JSON.stringify({date:new Date(document.getElementById('f_date').value).toISOString(),odometer:+document.getElementById('f_odo').value",
        "body:JSON.stringify({fuelType:(document.getElementById('f_fuel_type')?document.getElementById('f_fuel_type').value:''),date:new Date(document.getElementById('f_date').value).toISOString(),odometer:+document.getElementById('f_odo').value", 1)

    # Edición de repostaje: combustible por fila
    s = rep(s,
        "    const f=state.editingFillup;const u=fuelUnit(vehicle.fuelType);\n",
        "    const f=state.editingFillup;const efFuel=fillFuel(f,vehicle);const u=fuelUnit(efFuel);\n", 1)
    s = rep(s,
        "    <div class=\"form-group\"><label>${t('Date & Time')}</label><input type=\"datetime-local\" id=\"ef_date\"",
        "    ${isBifuel(vehicle)?'<div class=\"form-group\"><label>'+t('Fuel Type')+'</label><select id=\"ef_fuel_type\" onchange=\"efFuelChange()\">'+['CNG','Petrol'].map(x=>'<option value=\"'+x+'\" '+(x===efFuel?'selected':'')+'>'+t(x)+'</option>').join('')+'</select></div>':''}\n    <div class=\"form-group\"><label>${t('Date & Time')}</label><input type=\"datetime-local\" id=\"ef_date\"", 1)
    s = rep(s,
        "    <div class=\"form-group\"><label>${t('Amount ({unit})',{unit:u.unit})}</label><input type=\"text\" inputmode=\"decimal\" id=\"ef_fuel\"",
        "    <div class=\"form-group\"><label id=\"ef_amt_lbl\">${t('Amount ({unit})',{unit:u.unit})}</label><input type=\"text\" inputmode=\"decimal\" id=\"ef_fuel\"", 1)
    s = rep(s,
        "    <div class=\"form-group\"><label>${t('Price per {unit} ({currency})',{unit:u.unit,currency:curr})}</label><input type=\"text\" inputmode=\"decimal\" id=\"ef_price\"",
        "    <div class=\"form-group\"><label id=\"ef_pr_lbl\">${t('Price per {unit} ({currency})',{unit:u.unit,currency:curr})}</label><input type=\"text\" inputmode=\"decimal\" id=\"ef_price\"", 1)
    s = rep(s,
        "body:JSON.stringify({date:new Date(document.getElementById('ef_date').value).toISOString(),",
        "body:JSON.stringify({fuelType:(document.getElementById('ef_fuel_type')?document.getElementById('ef_fuel_type').value:''),date:new Date(document.getElementById('ef_date').value).toISOString(),", 1)

    # Historial global: combustible y unidad correctos por repostaje
    s = rep(s,
        "      ?esc(it.station||'—')+' <span style=\"color:var(--muted);font-size:.8rem\">· '+(it.fuelAmount||0).toFixed(1)+' @ '+money((it.pricePerUnit||0),3)+'</span>'",
        "      ?esc(it.station||'—')+' <span style=\"color:var(--muted);font-size:.8rem\">· '+esc(t(fillFuel(it,(state.vehicles||[]).find(v=>v.id===it.vehicleId)||{})))+' '+(it.fuelAmount||0).toFixed(1)+' '+fillUnit(it,(state.vehicles||[]).find(v=>v.id===it.vehicleId)||{}).unit+' @ '+money((it.pricePerUnit||0),3)+'</span>'", 1)

    # Widgets del panel: tarjeta de coche, recientes y precios por gasolinera con unidad por combustible
    s = rep(s,
        "  const amt=fl.reduce((s,f)=>s+(f.fuelAmount||0),0),avgP=amt>0?fl.reduce((s,f)=>s+(f.pricePerUnit||0)*(f.fuelAmount||0),0)/amt:0;\n",
        "  let amt=fl.reduce((s,f)=>s+(f.fuelAmount||0),0),avgP=amt>0?fl.reduce((s,f)=>s+(f.pricePerUnit||0)*(f.fuelAmount||0),0)/amt:0;\n  if(isBifuel(v)){const fc=fl.filter(f=>fillFuel(f,v)==='CNG');amt=fc.reduce((s,f)=>s+(f.fuelAmount||0),0);avgP=amt>0?fc.reduce((s,f)=>s+(f.pricePerUnit||0)*(f.fuelAmount||0),0)/amt:0;}\n", 1)
    s = rep(s,
        "const KV={consumption:[cons?nf(cons,1):'—',u.consumption],",
        "const KV={consumption:(isBifuel(v)&&S&&Array.isArray(S.byFuel)&&S.byFuel.length)?[(S.byFuel.filter(b=>b.avgConsumption>0).map(b=>nf(b.avgConsumption,1)+(b.fuelType==='CNG'?' kg':' L')).join(' · ')||'—'),t('Consumption')]:[cons?nf(cons,1):'—',u.consumption],", 1)
    s = rep(s,
        "+(fields.includes('lastFill')?(last?'<div class=\"last\">'+icon(v.fuelType==='Electric'?'zap':'fuel')+' '+formatDate(last.date)+' · '+money(last.pricePerUnit,3)+'/'+u.unit",
        "+(fields.includes('lastFill')?(last?'<div class=\"last\">'+icon(v.fuelType==='Electric'?'zap':'fuel')+' '+formatDate(last.date)+' · '+money(last.pricePerUnit,3)+'/'+fillUnit(last,v).unit", 1)
    s = rep(s,
        "const f=it.type==='fillup',v=vById[it.vehicleId]||{},u=fuelUnit(v.fuelType);",
        "const f=it.type==='fillup',v=vById[it.vehicleId]||{},u=fillUnit(it,v);", 1)
    s = rep(s,
        "D.per.forEach(p=>{const u=fuelUnit(p.v.fuelType).unit;p.fillups.filter(f=>new Date(f.date)>=since&&f.pricePerUnit>0&&f.fuelAmount>0&&!/^evcc#/.test(f.notes||'')).forEach(f=>{const nm=baseStation(f.station)||'—',k=nm+'\\u0001'+u;",
        "D.per.forEach(p=>{p.fillups.filter(f=>new Date(f.date)>=since&&f.pricePerUnit>0&&f.fuelAmount>0&&!/^evcc#/.test(f.notes||'')).forEach(f=>{const u=fillUnit(f,p.v).unit;const nm=baseStation(f.station)||'—',k=nm+'\\u0001'+u;", 1)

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

    # 9) Móvil: texto 1,5× más grande (presbicia +1,50)
    #    Bajo 900px (el mismo corte que el cambio automático a modo móvil) la raíz
    #    pasa de 16px a 24px: todo lo definido en rem/em crece un 50 %. Los
    #    controles y alturas que estaban en px se ajustan para que acompañen.
    mobile_css = """
/* ===== Móvil: texto 1,5× más grande (presbicia +1,50) ===== */
@media (max-width:899px){
  html{font-size:24px}
  body{font-size:1rem}
  .container{padding:.8rem}
  input::placeholder,textarea::placeholder{font-size:.7em}
  .unit-input input{padding-right:3rem}
  div[style*="justify-content:space-between"],div[style*="display:flex"][style*="gap:.5rem"]{flex-wrap:wrap}
  /* barra superior */
  .nav{gap:.25rem}
  .nav-brand{font-size:1rem;gap:.4rem}
  .nav-brand img{width:1.5rem;height:1.5rem}
  .nav-actions{gap:.25rem}
  .icon-btn,.nav .icon-btn{width:1.85rem;height:1.85rem}
  /* barra inferior */
  .tabbar{padding:.3rem .25rem calc(.3rem + env(safe-area-inset-bottom))}
  .tab{font-size:.7rem}
  .tab .ic{width:1.35rem;height:1.35rem}
  .tab-add{width:3.1rem;height:3.1rem;margin:-1.85rem .15rem .1rem}
  .tab-add .ic{width:1.6rem;height:1.6rem}
  /* cabeceras y filas con botones */
  .header{flex-wrap:wrap}
  .actions{flex-wrap:wrap}
  .actions .btn{padding-left:.7rem;padding-right:.7rem}
  .page-title{align-items:center}
  .page-title h1,.page-title h2{white-space:normal;overflow:visible;line-height:1.2;font-size:1.15rem}
  .setting-row{flex-wrap:wrap;gap:.35rem .6rem}
  .setting-row select{max-width:100%}
  /* tarjetas, listas e iconos */
  .summary .mini .m{min-width:3.5rem}
  .stats{grid-template-columns:repeat(2,minmax(0,1fr))}
  .stat-card{min-width:0;gap:.4rem;padding:.5rem .55rem}
  .stat-card>div{min-width:0}
  .stat-card .sic{width:1.75rem;height:1.75rem;border-radius:.45rem}
  .stat-card .value{font-size:1rem}
  .stat-card .label{font-size:.68rem;line-height:1.35;overflow-wrap:break-word}
  .list-ic{width:2.35rem;height:2.35rem}
  .mini-row .list-ic{width:2.1rem;height:2.1rem}
  .hist-row{padding:.55rem .6rem;gap:.5rem}
  .hist-row .list-ic{width:2rem;height:2rem}
  .sheet-opt .sic{width:2.4rem;height:2.4rem}
  .wtools .icon-btn{width:2rem;height:2rem}
  .auth-logo img{width:4rem;height:4rem}
  .car-card .kv{grid-template-columns:repeat(auto-fit,minmax(5.5rem,1fr))}
  /* interruptores */
  .toggle{width:2.75rem;height:1.5rem;flex-shrink:0}
  .toggle::after{width:1.1rem;height:1.1rem}
  .toggle.on::after{transform:translateX(1.25rem)}
  /* gráficas */
  .bar-group{height:9.5rem}
  .line-chart{height:7.5rem;margin-left:2.5rem}
  .vbar-chart{height:9rem}
  .widget.h-s .wbody{height:11rem}
  .widget.h-m .wbody{height:17rem}
  .widget.h-l .wbody{height:25rem}
  .month-col{min-width:3rem}
  .gbar{max-width:1.5rem}
  .gbar-val,.gbar-val.h{font-size:.68rem}
  .col-val{font-size:.7rem}
  .month-lbl{font-size:.7rem}
  .cog-label,.vbar-labels span,.filter-bar .fgrp>label,.car-card .kv span{font-size:.7rem}
  .chart-row .chart-label{width:5.6rem}
  .chart-row .chart-val{width:3.4rem}
  .chart-row .chart-bar{height:1.25rem}
  .cat-row{grid-template-columns:5rem 1fr auto;gap:.4rem}
  .monthly-bar .month-label{width:2.8rem}
  .monthly-bar .month-value{width:4rem}
  /* formularios */
  .form-group input,.form-group select{min-height:2.25rem}
  input[type="date"],input[type="datetime-local"]{font-size:.82rem}
  .form-group input[type="date"],.form-group input[type="datetime-local"]{font-size:.82rem}
  /* desplegables, tablas y adjuntos */
  .dropdown-menu{max-height:11rem}
  .cog-menu{min-width:12rem!important;max-height:18rem!important}
  .chk-list{grid-template-columns:1fr}
  .att{width:5.2rem;height:5.2rem}
  .form-group label.att{display:flex}
  .att.add{flex-direction:column;align-items:center;justify-content:center;gap:.35rem;line-height:1.2}
  .att.add .ic{width:1.6rem;height:1.6rem}
  .att .x{width:1.5rem;height:1.5rem;line-height:1.5rem}
}
/* Pantallas muy estrechas (≤383px): las cifras de la ficha pasan a una columna */
@media (max-width:383px){
  .stats{grid-template-columns:1fr}
}
"""
    gaso_css = """
/* ===== Gasolineras cercanas (formulario de repostaje) ===== */
.gaso-list{display:flex;flex-direction:column;gap:.4rem}
.gaso-item{display:flex;align-items:center;gap:.6rem;width:100%;text-align:left;padding:.55rem .65rem;border:1px solid var(--border);border-radius:.6rem;background:var(--bg);color:var(--text);cursor:pointer;font:inherit}
.gaso-item:hover{border-color:var(--accent)}
.gaso-item.sel{border-color:var(--accent);box-shadow:0 0 0 2px var(--accent) inset}
.gaso-dist{flex:0 0 3.4rem;font-weight:700;font-size:.82rem;color:var(--accent)}
.gaso-info{flex:1;min-width:0;display:flex;flex-direction:column}
.gaso-info strong{font-size:.9rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.gaso-info small{font-size:.72rem;color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.gaso-precio{flex:0 0 auto;font-weight:700;font-size:.95rem;white-space:nowrap}
.gaso-head{display:flex;justify-content:space-between;gap:.5rem;flex-wrap:wrap;font-size:.75rem;color:var(--muted);margin-bottom:.35rem}
.gaso-nota{font-size:.8rem;color:var(--muted);padding:.35rem 0}
.gaso-foot{display:flex;justify-content:space-between;gap:.5rem;align-items:center;flex-wrap:wrap;margin-top:.45rem;font-size:.75rem;color:var(--muted)}
.gaso-link{background:none;border:none;padding:0;color:var(--accent);text-decoration:underline;cursor:pointer;font:inherit}
"""
    s = rep(s, "</style>\n</head>", gaso_css + mobile_css + "</style>\n</head>", 1)

    open(DST, "w", encoding="utf-8").write(s)
    print(f"escrito {DST} ({len(s)} bytes)")


if __name__ == "__main__":
    main()
