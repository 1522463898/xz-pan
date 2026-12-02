<?php
require_once __DIR__ . '/browser-block.php';

/**
 * 独立后台管理页
 * 访问：<站点>/admin/  或  <站点>/admin.php
 * 未登录会先显示管理员登录；非管理员账号会被拒绝。
 * 安装时创建的管理员是「超级管理员」，其管理员身份不可被取消。
 * 样式：TailwindCSS + Font Awesome（本地自托管）
 */
require_once __DIR__ . '/inc/core.php';

// 计算应用根路径（本文件可能在 /admin/ 子目录，也可能在根）
$dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
if (basename($dir) === 'admin') $dir = rtrim(str_replace('\\', '/', dirname($dir)), '/');
$APP = $dir;                    // 例如 '' 或 '/pan'
$siteName = htmlspecialchars((string)cfg('site_name', SITE_NAME));
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" type="image/png" href="<?= $APP ?>/assets/favicon.png">
<link rel="apple-touch-icon" href="<?= $APP ?>/assets/apple-touch-icon.png">
<title>后台管理 · <?= $siteName ?></title>
<link rel="stylesheet" href="<?= $APP ?>/assets/vendor/tailwind.css">
<link rel="stylesheet" href="<?= $APP ?>/assets/vendor/fontawesome/css/all.min.css">
<style>
  .hide{display:none !important}
  .thin::-webkit-scrollbar{width:8px;height:8px}
  .thin::-webkit-scrollbar-thumb{background:rgba(120,135,165,.35);border-radius:8px}
</style>
</head>
<body class="font-sans bg-slate-100 text-slate-800 antialiased">

<div id="app"></div>
<div id="toast" class="fixed left-1/2 top-4 -translate-x-1/2 z-[999] px-4 py-2.5 rounded-xl bg-slate-900 text-white text-[13px]
     opacity-0 transition-opacity duration-200 pointer-events-none shadow-lg"></div>

<script>
const API  = '<?= $APP ?>/api.php?act=';
const HOME = '<?= $APP ?>/index.php';
const LOGO = '<?= $APP ?>/assets/logo.png';
const SITE = <?= json_encode($siteName, JSON_UNESCAPED_UNICODE) ?>;
let ME=null, CFG=null, MOUNTS=[], PKGS=[], PAGE='stat';

const $=s=>document.querySelector(s);
function toast(m){const t=$('#toast');t.textContent=m;t.classList.remove('opacity-0');
  clearTimeout(t._t);t._t=setTimeout(()=>t.classList.add('opacity-0'),2600);}
function esc(s){return (s==null?'':String(s)).replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));}
async function readJson(res){
  const txt=await res.text();
  try{ return JSON.parse(txt); }
  catch(e){
    const snip=txt.replace(/\s+/g,' ').trim().slice(0,180);
    const msg='接口返回异常（HTTP '+res.status+'）'+(snip?('：'+snip):'：响应为空');
    if(window.console&&console.error)console.error('[api]',msg,'\n原始响应：',txt);
    return {error:msg};
  }
}
async function api(act,params={}){
  const fd=new FormData();
  for(const k in params){const v=params[k];if(Array.isArray(v))v.forEach(x=>fd.append(k+'[]',x));else fd.append(k,v);}
  let j;
  try{ j=await readJson(await fetch(API+act,{method:'POST',body:fd})); }
  catch(e){ j={error:'网络请求失败：'+e.message}; }
  if(j.error)toast(j.error);
  return j;
}
async function apig(act,params={}){
  const q=new URLSearchParams(params).toString();
  let j;
  try{ j=await readJson(await fetch(API+act+(q?'&'+q:''))); }
  catch(e){ j={error:'网络请求失败：'+e.message}; }
  if(j.error)toast(j.error);
  return j;
}

/* 通用样式片段 */
const CARD='bg-white border border-slate-200 rounded-2xl p-6 mb-4 shadow-[0_12px_34px_-26px_rgba(20,40,90,.6)]';
const BTN='inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg border border-slate-200 bg-white text-slate-700 text-[13px] cursor-pointer hover:bg-slate-50 transition';
const BTN_P='inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg border-0 bg-gradient-to-br from-brand-500 to-accent-500 text-white text-[13px] cursor-pointer shadow-[0_10px_22px_-12px_rgba(59,108,255,1)] hover:brightness-105 transition';
const BTN_D='inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-red-200 bg-white text-red-500 text-[12.5px] cursor-pointer hover:bg-red-50 transition';
const BTN_S='inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white text-slate-700 text-[12.5px] cursor-pointer hover:bg-slate-50 transition';
const INP='w-full px-3 py-2.5 rounded-lg border border-slate-200 bg-slate-50 text-sm outline-none focus:border-brand-500 focus:bg-white focus:ring-4 focus:ring-brand-500/15 transition';
const LBL='block text-xs font-semibold text-slate-500 mb-1.5';
const TH='px-2.5 py-2 text-left text-[12px] font-semibold text-slate-500 border-b border-slate-100';
const TD='px-2.5 py-2.5 text-[13px] border-b border-slate-50';

/* ================= 登录 ================= */
function renderLogin(msg){
  $('#app').innerHTML=`
  <div class="min-h-screen flex items-center justify-center p-5"
       style="background:radial-gradient(60% 60% at 20% 15%,rgba(59,108,255,.35),transparent 60%),radial-gradient(50% 50% at 85% 80%,rgba(139,92,246,.32),transparent 60%),#0b1226">
    <div class="w-[352px] max-w-[92vw] bg-white/95 rounded-2xl p-7 shadow-[0_30px_70px_-20px_rgba(0,0,0,.6)]">
      <img src="${LOGO}" alt="" class="w-11 h-11 rounded-xl mb-3 shadow-[0_10px_24px_-10px_rgba(59,108,255,.9)]">
      <h1 class="m-0 mb-1 text-lg font-bold">后台管理</h1>
      <p class="m-0 mb-4 text-[12.5px] text-slate-500">${esc(SITE)} · 仅管理员可登录</p>
      <label class="${LBL}">管理员账号</label>
      <input id="lUser" placeholder="用户名或邮箱" autocomplete="username" class="${INP}">
      <label class="${LBL} mt-3">密码</label>
      <input id="lPass" type="password" autocomplete="current-password" class="${INP}">
      <div class="flex gap-2.5 mt-5">
        <button class="${BTN_P} flex-1 justify-center py-2.5" id="lBtn" onclick="doLogin()">
          <i class="fa-solid fa-right-to-bracket"></i>登录后台</button>
      </div>
      <div class="text-red-500 text-[13px] mt-2.5 min-h-[18px]" id="lErr">${esc(msg||'')}</div>
      <div class="text-[12px] text-slate-400 mt-1">
        <a href="${HOME}" class="text-brand-500 no-underline hover:underline">
          <i class="fa-solid fa-arrow-left"></i> 返回网盘首页</a></div>
    </div>
  </div>`;
  const pass=$('#lPass');if(pass)pass.addEventListener('keydown',e=>{if(e.key==='Enter')doLogin();});
}
async function doLogin(){
  const u=$('#lUser').value.trim(),p=$('#lPass').value;
  if(!u||!p){$('#lErr').textContent='请输入账号和密码';return;}
  const btn=$('#lBtn');btn.disabled=true;
  const j=await api('login',{username:u,password:p});
  btn.disabled=false;
  if(!j.ok){$('#lErr').textContent=j.error||'登录失败';return;}
  if(!j.user||!j.user.is_admin){await api('logout');$('#lErr').textContent='该账号不是管理员';return;}
  ME=j.user;renderShell();go('stat');
}
async function logoutAdmin(){await api('logout');ME=null;renderLogin();}

/* ================= 骨架 ================= */
const NAV=[
  ['stat','fa-chart-simple','概览'],
  ['cfg','fa-gear','系统设置'],
  ['mail','fa-envelope','邮件设置'],
  ['sto','fa-hard-drive','存储管理'],
  ['pkg','fa-gem','会员套餐'],
  ['card','fa-ticket','卡密'],
  ['user','fa-users','用户']
];
function renderShell(){
  $('#app').innerHTML=`
  <div class="flex min-h-screen flex-col md:flex-row">
    <aside class="md:w-56 shrink-0 bg-gradient-to-b from-[#101a33] to-[#0a1224] text-slate-300 p-4
                  flex md:flex-col gap-1 md:gap-0 overflow-x-auto md:overflow-visible">
      <div class="flex items-center gap-2.5 font-extrabold text-white text-base px-1.5 pb-4 shrink-0">
        <img src="${LOGO}" alt="" class="w-8 h-8 rounded-[10px] object-cover shadow-[0_8px_18px_-8px_rgba(59,108,255,.95)]">
        <span class="hidden md:inline">管理后台</span>
      </div>
      <nav class="flex md:flex-col gap-1 flex-1" id="nav">
        ${NAV.map(n=>`<button data-p="${n[0]}" onclick="go('${n[0]}')"
          class="flex items-center gap-2.5 px-3 py-2.5 rounded-xl border-0 bg-transparent text-slate-300 text-sm
                 cursor-pointer whitespace-nowrap text-left w-full hover:bg-white/10 hover:text-white transition">
          <i class="fa-solid ${n[1]} w-4 text-center"></i><span>${n[2]}</span></button>`).join('')}
      </nav>
      <div class="hidden md:flex flex-col gap-2 mt-auto pt-4 border-t border-white/10 text-[12.5px]">
        <a href="${HOME}" target="_blank" class="text-slate-400 no-underline hover:text-white transition">
          <i class="fa-solid fa-arrow-up-right-from-square mr-1"></i>打开网盘</a>
        <a href="javascript:logoutAdmin()" class="text-slate-400 no-underline hover:text-white transition">
          <i class="fa-solid fa-right-from-bracket mr-1"></i>退出登录（${esc(ME.name||ME.username)}）</a>
      </div>
    </aside>
    <main id="main" class="flex-1 p-5 md:p-7 max-w-[1180px]"></main>
  </div>`;
}
function go(p){
  PAGE=p;
  document.querySelectorAll('#nav button').forEach(b=>{
    const on=b.dataset.p===p;
    b.className='flex items-center gap-2.5 px-3 py-2.5 rounded-xl border-0 text-sm cursor-pointer whitespace-nowrap text-left w-full transition '
      +(on?'bg-gradient-to-br from-brand-500 to-accent-500 text-white shadow-[0_10px_22px_-12px_rgba(59,108,255,1)]'
          :'bg-transparent text-slate-300 hover:bg-white/10 hover:text-white');
  });
  const m=$('#main');m.innerHTML='<div class="text-slate-400 text-sm">加载中…</div>';
  if(p==='stat') renderStat();
  if(p==='cfg')  renderCfg();
  if(p==='mail') renderMail();
  if(p==='sto')  renderSto();
  if(p==='pkg')  renderPkg();
  if(p==='card') renderCard();
  if(p==='user') renderUser();
}
const pageTitle=(icon,t)=>`<h2 class="m-0 mb-4 text-xl font-bold flex items-center gap-2.5">
  <i class="fa-solid ${icon} text-brand-500"></i>${t}</h2>`;

/* ================= 概览 ================= */
async function renderStat(){
  const j=await apig('admin_stats');if(!j.ok)return;
  const s=j.stats||{};
  const items=[['fa-users','注册用户',s.users||0],['fa-crown','有效会员',s.members||0],
    ['fa-gem','会员套餐',s.packages||0],['fa-ticket','未用卡密',s.cards_unused||0],
    ['fa-share-nodes','分享链接',s.shares||0]];
  $('#main').innerHTML=pageTitle('fa-chart-simple','概览')+
    `<div class="grid gap-4" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr))">
      ${items.map(i=>`<div class="bg-white border border-slate-200 rounded-2xl px-5 py-4">
        <div class="text-brand-500 text-xl mb-2"><i class="fa-solid ${i[0]}"></i></div>
        <b class="block text-2xl font-extrabold text-brand-500 leading-tight">${i[2]}</b>
        <span class="text-[12.5px] text-slate-500">${i[1]}</span></div>`).join('')}
    </div>`;
}

/* ================= 系统设置 ================= */
async function renderCfg(){
  const j=await apig('admin_config');if(!j.ok)return;
  CFG=j.config;MOUNTS=j.mounts||[];
  const warn=(j.dav_code!==207)?`<div class="text-[12.5px] text-red-500 mb-2">
      <i class="fa-solid fa-triangle-exclamation"></i> 无法读取 OpenList 根目录（HTTP ${j.dav_code}），请检查地址/账号。</div>`:'';
  $('#main').innerHTML=pageTitle('fa-gear','系统设置')+`
   <div class="${CARD}">
     <h3 class="m-0 mb-3 text-[15px] font-bold flex items-center gap-2"><i class="fa-solid fa-globe text-brand-500"></i>站点</h3>
     <div class="grid gap-3" style="grid-template-columns:repeat(auto-fit,minmax(220px,1fr))">
       <div><label class="${LBL}">站点名称</label><input id="c_site" value="${esc(CFG.site_name)}" class="${INP}"></div>
       <div><label class="${LBL}">免费用户配额（MB）</label><input id="c_quota" value="${esc(CFG.free_quota_mb)}" class="${INP}"></div>
     </div>
     <label class="flex items-center gap-2 mt-3.5 text-sm cursor-pointer">
       <input type="checkbox" id="c_reg" class="w-4 h-4 accent-brand-500" ${CFG.register_open=='1'?'checked':''}> 开放注册</label>
   </div>
   <div class="${CARD}">
     <h3 class="m-0 mb-3 text-[15px] font-bold flex items-center gap-2"><i class="fa-solid fa-hard-drive text-brand-500"></i>WebDAV 全局默认连接</h3>
     ${warn}
     <div class="grid gap-3" style="grid-template-columns:repeat(auto-fit,minmax(220px,1fr))">
       <div><label class="${LBL}">WebDAV 地址</label><input id="c_url" value="${esc(CFG.ol_url)}" class="${INP}"></div>
       <div><label class="${LBL}">OpenList 用户名</label><input id="c_user" value="${esc(CFG.ol_user)}" class="${INP}"></div>
       <div><label class="${LBL}">OpenList 密码</label><input id="c_pass" value="${esc(CFG.ol_pass)}" class="${INP}"></div>
     </div>
     <div class="text-[12px] text-slate-400 mt-2">
       这是<b>全局默认连接</b>：存储管理里某个存储的地址/账号/密码留空时，就用这里填的。
       各网盘挂载（quark / UC / 123…）请到 <a href="javascript:go('sto')" class="text-brand-500 hover:underline">存储管理</a> 里添加和排优先级。</div>
   </div>
   <button class="${BTN_P}" onclick="saveCfg()"><i class="fa-solid fa-floppy-disk"></i>保存系统设置</button>`;
}
function saveCfg(){
  const p={site_name:$('#c_site').value,ol_url:$('#c_url').value,ol_user:$('#c_user').value,
    ol_pass:$('#c_pass').value,
    free_quota_mb:$('#c_quota').value,register_open:$('#c_reg').checked?'1':'0'};
  api('admin_config_save',p).then(j=>{if(j.ok)toast('已保存');});
}

/* ================= 邮件设置 ================= */
async function renderMail(){
  const j=await apig('admin_config');if(!j.ok)return;
  CFG=j.config;
  $('#main').innerHTML=pageTitle('fa-envelope','邮件设置（注册验证码）')+`
   <div class="${CARD}">
     <h3 class="m-0 mb-3 text-[15px] font-bold flex items-center gap-2"><i class="fa-solid fa-paper-plane text-brand-500"></i>SMTP 发信</h3>
     <div class="grid gap-3" style="grid-template-columns:repeat(auto-fit,minmax(220px,1fr))">
       <div><label class="${LBL}">SMTP 服务器</label><input id="m_host" value="${esc(CFG.mail_host)}" class="${INP}"></div>
       <div><label class="${LBL}">端口</label><input id="m_port" value="${esc(CFG.mail_port)}" class="${INP}"></div>
       <div><label class="${LBL}">加密方式</label><select id="m_secure" class="${INP}">
         <option value="ssl" ${CFG.mail_secure==='ssl'?'selected':''}>SSL（465）</option>
         <option value="tls" ${CFG.mail_secure==='tls'?'selected':''}>STARTTLS（587）</option></select></div>
       <div><label class="${LBL}">发件邮箱</label><input id="m_user" value="${esc(CFG.mail_user)}" class="${INP}"></div>
       <div><label class="${LBL}">邮箱授权码</label><input id="m_pass" value="${esc(CFG.mail_pass)}" class="${INP}"></div>
       <div><label class="${LBL}">发件人名称</label><input id="m_from" value="${esc(CFG.mail_from_name)}" class="${INP}"></div>
     </div>
     <label class="flex items-center gap-2 mt-3.5 text-sm cursor-pointer">
       <input type="checkbox" id="m_verify" class="w-4 h-4 accent-brand-500" ${CFG.mail_verify=='1'?'checked':''}> 注册时必须填写邮箱验证码</label>
     <div class="text-[12px] text-slate-400 mt-2">QQ 邮箱需在「设置 → 账户」开启 SMTP 服务并生成<b>授权码</b>（不是登录密码）。</div>
   </div>
   <div class="flex items-center gap-3 flex-wrap">
     <button class="${BTN_P}" onclick="saveMail()"><i class="fa-solid fa-floppy-disk"></i>保存邮件设置</button>
     <button class="${BTN}" onclick="testMail()"><i class="fa-solid fa-vial"></i>发送测试邮件</button>
     <span class="text-[13px]" id="mailMsg"></span>
   </div>`;
}
function mailParams(){
  return {mail_host:$('#m_host').value.trim(),mail_port:$('#m_port').value.trim(),
    mail_secure:$('#m_secure').value,mail_user:$('#m_user').value.trim(),
    mail_pass:$('#m_pass').value.trim(),mail_from_name:$('#m_from').value.trim(),
    mail_verify:$('#m_verify').checked?'1':'0'};
}
function saveMail(){api('admin_config_save',mailParams()).then(j=>{if(j.ok)toast('邮件设置已保存');});}
async function testMail(){
  if(!(await api('admin_config_save',mailParams())).ok)return;
  const j=await api('mail_test',{email:$('#m_user').value.trim()});
  const el=$('#mailMsg');
  if(j.ok){el.className='text-[13px] text-green-600';el.textContent=j.msg||'测试邮件已发送';toast('测试邮件已发送');}
  else{el.className='text-[13px] text-red-500';el.textContent=j.error||'发送失败';}
}

/* ================= 会员套餐 ================= */
async function renderPkg(){
  const j=await apig('admin_packages');if(!j.ok)return;
  PKGS=j.items||[];
  $('#main').innerHTML=pageTitle('fa-gem','会员套餐')+`
   <div class="${CARD}">
     <div class="mb-3"><button class="${BTN_P}" onclick="pkgEdit(0)"><i class="fa-solid fa-plus"></i>新增套餐</button></div>
     <div class="overflow-x-auto thin"><table class="w-full border-collapse">
       <tr><th class="${TH}">名称</th><th class="${TH}">天数</th><th class="${TH}">配额(MB)</th>
           <th class="${TH}">价格</th><th class="${TH}">说明</th><th class="${TH}">排序</th><th class="${TH}"></th></tr>
       ${PKGS.map(p=>`<tr>
         <td class="${TD} font-semibold">${esc(p.name)}</td><td class="${TD}">${p.days}</td>
         <td class="${TD}">${p.quota_mb}</td><td class="${TD}">¥${p.price}</td>
         <td class="${TD}">${esc(p.description)}</td><td class="${TD}">${p.sort||0}</td>
         <td class="${TD} whitespace-nowrap">
           <button class="${BTN_S}" onclick="pkgEdit(${p.id})"><i class="fa-solid fa-pen"></i>编辑</button>
           <button class="${BTN_D}" onclick="pkgDel(${p.id})"><i class="fa-solid fa-trash"></i>删除</button></td></tr>`).join('')}
     </table></div>
   </div>`;
}
function pkgEdit(id){
  const it=id?(PKGS.find(x=>x.id==id)||{}):{name:'',days:30,quota_mb:10240,price:0,description:'',sort:0};
  $('#main').innerHTML=pageTitle(id?'fa-pen':'fa-plus',(id?'编辑':'新增')+'套餐')+`
   <div class="${CARD}">
     <div class="grid gap-3" style="grid-template-columns:repeat(auto-fit,minmax(200px,1fr))">
       <div><label class="${LBL}">名称</label><input id="p_name" value="${esc(it.name)}" class="${INP}"></div>
       <div><label class="${LBL}">天数</label><input id="p_days" value="${it.days}" class="${INP}"></div>
       <div><label class="${LBL}">配额(MB)</label><input id="p_quota" value="${it.quota_mb}" class="${INP}"></div>
       <div><label class="${LBL}">价格</label><input id="p_price" value="${it.price}" class="${INP}"></div>
       <div><label class="${LBL}">排序</label><input id="p_sort" value="${it.sort||0}" class="${INP}"></div>
     </div>
     <label class="${LBL} mt-3">说明</label><input id="p_desc" value="${esc(it.description)}" class="${INP}">
     <div class="flex gap-2.5 mt-5">
       <button class="${BTN}" onclick="renderPkg()"><i class="fa-solid fa-arrow-left"></i>返回</button>
       <button class="${BTN_P}" onclick="pkgSave(${id})"><i class="fa-solid fa-floppy-disk"></i>保存</button></div>
   </div>`;
}
function pkgSave(id){
  const p={id:id||0,name:$('#p_name').value.trim(),days:$('#p_days').value,quota_mb:$('#p_quota').value,
    price:$('#p_price').value,description:$('#p_desc').value,sort:$('#p_sort').value};
  if(!p.name){toast('名称必填');return;}
  api('admin_package_save',p).then(j=>{if(j.ok){toast('已保存');renderPkg();}});
}
function pkgDel(id){
  if(!confirm('确认删除该套餐？'))return;
  api('admin_package_del',{id}).then(j=>{if(j.ok){toast('已删除');renderPkg();}});
}

/* ================= 卡密 ================= */
async function renderCard(){
  const jp=await apig('admin_packages');PKGS=jp.items||[];
  const opts=PKGS.map(p=>`<option value="${p.id}">${esc(p.name)}（${p.days}天）</option>`).join('');
  $('#main').innerHTML=pageTitle('fa-ticket','卡密')+`
   <div class="${CARD}">
     <h3 class="m-0 mb-3 text-[15px] font-bold flex items-center gap-2"><i class="fa-solid fa-wand-magic-sparkles text-brand-500"></i>生成卡密</h3>
     <div class="grid gap-3" style="grid-template-columns:repeat(auto-fit,minmax(200px,1fr))">
       <div><label class="${LBL}">套餐</label><select id="k_pkg" class="${INP}">${opts||'<option value="">请先创建套餐</option>'}</select></div>
       <div><label class="${LBL}">数量（1-500）</label><input id="k_cnt" value="10" class="${INP}"></div>
       <div><label class="${LBL}">批次备注</label><input id="k_batch" placeholder="可选" class="${INP}"></div>
     </div>
     <div class="mt-4"><button class="${BTN_P}" onclick="genCards()"><i class="fa-solid fa-bolt"></i>生成</button></div>
     <div id="k_out"></div>
   </div>
   <div class="${CARD}">
     <h3 class="m-0 mb-3 text-[15px] font-bold flex items-center gap-2"><i class="fa-solid fa-list text-brand-500"></i>卡密列表</h3>
     <div id="k_list" class="text-slate-400 text-sm">加载中…</div>
   </div>`;
  loadCards();
}
async function loadCards(){
  const j=await apig('admin_cards');if(!j.ok)return;
  const el=$('#k_list');if(!el)return;
  el.innerHTML=`<div class="overflow-x-auto thin"><table class="w-full border-collapse">
    <tr><th class="${TH}">卡密</th><th class="${TH}">套餐</th><th class="${TH}">状态</th>
        <th class="${TH}">批次</th><th class="${TH}">创建时间</th></tr>
    ${(j.items||[]).map(c=>`<tr>
      <td class="${TD} font-mono">${esc(c.code)}</td><td class="${TD}">${esc(c.pname||'')}</td>
      <td class="${TD}">${c.status==1
        ?'<span class="inline-block px-2 py-0.5 rounded-md bg-slate-100 text-slate-500 text-[11px]">已用</span>'
        :'<span class="inline-block px-2 py-0.5 rounded-md bg-green-50 text-green-600 text-[11px]">未用</span>'}</td>
      <td class="${TD}">${esc(c.batch||'')}</td><td class="${TD}">${esc(c.created_at||'')}</td></tr>`).join('')}
  </table></div>`;
}
async function genCards(){
  const pid=$('#k_pkg').value,cnt=$('#k_cnt').value,batch=$('#k_batch').value;
  if(!pid){toast('请先创建并选择套餐');return;}
  const j=await api('admin_cards_gen',{package_id:pid,count:cnt,batch});
  if(j.ok){
    toast('已生成 '+j.count+' 条卡密');
    $('#k_out').innerHTML=`<pre class="whitespace-pre-wrap break-all bg-slate-900 text-slate-200 p-3.5 rounded-xl text-[13px] max-h-[280px] overflow-auto thin mt-3">${esc((j.codes||[]).join('\n'))}</pre>`;
    loadCards();
  }
}

/* ================= 用户 ================= */
async function renderUser(){
  const j=await apig('admin_users');if(!j.ok)return;
  const sid=j.super_admin_id;
  $('#main').innerHTML=pageTitle('fa-users','用户')+`
   <div class="${CARD}">
     <div class="text-[12.5px] text-slate-400 mb-3">
       <i class="fa-solid fa-shield-halved text-amber-500"></i>
       安装时创建的管理员是<b>超级管理员</b>，其管理员身份不可取消（勾选框已锁定）。</div>
     <div class="overflow-x-auto thin"><table class="w-full border-collapse">
       <tr><th class="${TH}">ID</th><th class="${TH}">用户名</th><th class="${TH}">名称</th>
           <th class="${TH}">邮箱</th><th class="${TH}">管理员</th><th class="${TH}">会员至</th><th class="${TH}"></th></tr>
       ${(j.items||[]).map(u=>`<tr>
         <td class="${TD}">${u.id}</td>
         <td class="${TD} font-semibold">${esc(u.username)}</td>
         <td class="${TD}">${esc(u.name)}</td>
         <td class="${TD} text-slate-500">${esc(u.email||'-')}</td>
         <td class="${TD}">${u.super
            ?`<span class="inline-flex items-center gap-1.5 text-amber-600 text-[12.5px] font-semibold">
                <i class="fa-solid fa-shield-halved"></i>超级管理员
                <input type="checkbox" checked disabled class="w-4 h-4 accent-amber-500 opacity-60"></span>`
            :`<input type="checkbox" class="w-4 h-4 accent-brand-500 cursor-pointer" ${+u.is_admin===1?'checked':''}
                onchange="setAdmin(${u.id},this.checked)">`}</td>
         <td class="${TD}">${u.member_until||'-'}</td>
         <td class="${TD}"><button class="${BTN_S}" onclick='setName(${u.id},${JSON.stringify(u.name)})'>
           <i class="fa-solid fa-pen"></i>改名</button></td></tr>`).join('')}
     </table></div>
   </div>`;
}
function setAdmin(id,v){api('admin_user_save',{id,is_admin:v?1:0}).then(j=>{if(j.ok)toast('已更新');else renderUser();});}
function setName(id,old){
  const n=prompt('修改名称：',old);if(!n)return;
  api('admin_user_save',{id,name:n}).then(j=>{if(j.ok){toast('已更新');renderUser();}});
}

/* ================= 存储管理 ================= */
let STOS=[], STO_MOUNTS=[];
const GB=1024*1024*1024;
function fmtGB(b){ b=(+b||0)/GB; return b>=100?Math.round(b):+b.toFixed(2); }

async function renderSto(){
  const j=await apig('admin_storages');if(!j.ok)return;
  STOS=j.items||[]; STO_MOUNTS=j.mounts||[];
  const badge=(t,cls)=>`<span class="inline-block px-2 py-0.5 rounded-md text-[11px] ${cls}">${t}</span>`;
  const bar=s=>{
    const cap=+s.capacity_bytes, used=+s.used_bytes;
    if(!cap)return `<span class="text-[12px] text-slate-400">不限容量</span>`;
    const pct=Math.min(100,Math.round(used/cap*100));
    const cls=pct>=100?'bg-red-500':pct>=85?'bg-amber-500':'bg-brand-500';
    return `<div class="flex items-center gap-2">
      <div class="w-28 h-1.5 rounded-full bg-slate-200 overflow-hidden shrink-0">
        <div class="h-full rounded-full ${cls}" style="width:${pct}%"></div></div>
      <span class="text-[12px] ${pct>=100?'text-red-500 font-semibold':'text-slate-500'}">${pct}%</span></div>`;
  };
  $('#main').innerHTML=pageTitle('fa-hard-drive','存储管理')+`
   <div class="${CARD}">
     <div class="flex items-start gap-3 flex-wrap mb-4 px-4 py-3 rounded-xl bg-brand-50/60 ring-1 ring-brand-100">
       <i class="fa-solid fa-circle-info text-brand-500 mt-0.5"></i>
       <div class="text-[12.5px] text-slate-600 leading-relaxed flex-1">
         一个存储 = OpenList 里的一个挂载（如 quark / UC / 123）。<b>按优先级从上到下使用</b>：
         新注册用户分配到第一个未满的存储；用户上传时当前存储已满，会<b>自动切换到下一个有空间的存储</b>
         （老文件仍在原存储，文件列表会合并展示，不会丢）。
         容量填 <b>0 表示不限</b>；用量是近似统计（上传/复制累加、删文件扣减），可在编辑里手动校正。
       </div>
       <button class="${BTN_P}" onclick="stoEdit(0)"><i class="fa-solid fa-plus"></i>新增存储</button>
     </div>
     <div class="overflow-x-auto thin"><table class="w-full border-collapse">
       <tr><th class="${TH}">顺序</th><th class="${TH}">名称</th><th class="${TH}">挂载</th>
           <th class="${TH}">用量 / 容量</th><th class="${TH}">状态</th><th class="${TH}">用户数</th><th class="${TH}"></th></tr>
       ${STOS.length ? STOS.map(s=>`<tr>
         <td class="${TD} whitespace-nowrap">
           <button class="${BTN_S}" onclick="stoOp(${s.id},'up')" title="上移" ${s.priority<=1?'disabled style="opacity:.35"':''}><i class="fa-solid fa-arrow-up"></i></button>
           <button class="${BTN_S}" onclick="stoOp(${s.id},'down')" title="下移" ${s.priority>=STOS.length?'disabled style="opacity:.35"':''}><i class="fa-solid fa-arrow-down"></i></button>
         </td>
         <td class="${TD} font-semibold">${esc(s.name)}</td>
         <td class="${TD}"><span class="font-mono text-[12.5px]">${esc(s.root)}</span>
             ${s.url||s.user?'<div class="text-[11px] text-slate-400">独立连接</div>':''}</td>
         <td class="${TD}">${bar(s)}
             <div class="text-[11.5px] text-slate-400 mt-0.5">${fmtGB(s.used_bytes)} GB${+s.capacity_bytes?' / '+fmtGB(s.capacity_bytes)+' GB':''}</div></td>
         <td class="${TD}">${s.full?badge('已满','bg-red-50 text-red-500 '):''}
             ${s.enabled==1?badge('启用','bg-green-50 text-green-600'):badge('停用','bg-slate-100 text-slate-500')}</td>
         <td class="${TD}">${s.users}</td>
         <td class="${TD} whitespace-nowrap">
           <button class="${BTN_S}" onclick="stoEdit(${s.id})" title="编辑"><i class="fa-solid fa-pen"></i></button>
           <button class="${BTN_S}" onclick="stoTest(${s.id})" title="测试连接"><i class="fa-solid fa-plug-circle-bolt"></i></button>
           <button class="${BTN_S}" onclick="stoOp(${s.id},'toggle')" title="启用/停用"><i class="fa-solid fa-power-off"></i></button>
           <button class="${BTN_D}" onclick="stoOp(${s.id},'del')" title="删除"><i class="fa-solid fa-trash"></i></button>
         </td></tr>`).join('')
       : `<tr><td class="${TD} text-slate-400" colspan="7">还没有存储，点右上角「新增存储」</td></tr>`}
     </table></div>
   </div>`;
}
function stoEdit(id){
  const it=id?(STOS.find(x=>x.id==id)||{}):{name:'',root:'',url:'',user:'',pass:'',capacity_bytes:0,used_bytes:0,enabled:1};
  const dl=STO_MOUNTS.map(m=>`<option value="${esc(m)}">`).join('');
  const usesGlobal=!(it.url||it.user||it.pass);
  $('#main').innerHTML=pageTitle(id?'fa-pen':'fa-plus',(id?'编辑':'新增')+'存储')+`
   <div class="${CARD}">
     <div class="grid gap-3" style="grid-template-columns:repeat(auto-fit,minmax(200px,1fr))">
       <div><label class="${LBL}">名称</label><input id="s_name" value="${esc(it.name)}" placeholder="如 夸克网盘" class="${INP}"></div>
       <div><label class="${LBL}">挂载根目录</label>
         <input id="s_root" value="${esc(it.root)}" list="mountList" placeholder="如 quark" class="${INP}">
         <datalist id="mountList">${dl}</datalist></div>
       <div><label class="${LBL}">容量（GB，0=不限）</label><input id="s_cap" value="${it.capacity_bytes?fmtGB(it.capacity_bytes):0}" inputmode="decimal" class="${INP}"></div>
       ${id?`<div><label class="${LBL}">已用（GB，手动校正）</label><input id="s_used" value="${fmtGB(it.used_bytes)}" inputmode="decimal" class="${INP}"></div>`:''}
     </div>
     <label class="flex items-center gap-2 mt-4 text-sm cursor-pointer">
       <input type="checkbox" id="s_glb" class="w-4 h-4 accent-brand-500" ${usesGlobal?'checked':''} onchange="stoGlbToggle()">
       使用全局默认连接（系统设置里的 WebDAV 地址/账号）</label>
     <div id="s_conn" class="${usesGlobal?'hidden':''}">
       <div class="grid gap-3 mt-3" style="grid-template-columns:repeat(auto-fit,minmax(200px,1fr))">
         <div><label class="${LBL}">WebDAV 地址（留空=全局）</label><input id="s_url" value="${esc(it.url||'')}" placeholder="https://…/dav" class="${INP}"></div>
         <div><label class="${LBL}">用户名（留空=全局）</label><input id="s_user" value="${esc(it.user||'')}" class="${INP}"></div>
         <div><label class="${LBL}">密码（留空=全局）</label><input id="s_pass" type="password" value="${esc(it.pass||'')}" class="${INP}"></div>
       </div>
     </div>
     <label class="flex items-center gap-2 text-sm cursor-pointer mt-4">
       <input type="checkbox" id="s_en" class="w-4 h-4 accent-brand-500" ${(!id||it.enabled==1)?'checked':''}> 启用（参与分配与自动切换）</label>
     <div class="flex gap-2.5 mt-5">
       <button class="${BTN}" onclick="renderSto()"><i class="fa-solid fa-arrow-left"></i>返回</button>
       <button class="${BTN_P}" onclick="stoSave(${id})"><i class="fa-solid fa-floppy-disk"></i>保存</button>
     </div>
   </div>`;
}
function stoGlbToggle(){ const c=$('#s_glb'); if(c)c.checked?$('#s_conn').classList.add('hidden'):$('#s_conn').classList.remove('hidden'); }
function stoSave(id){
  const p={id:id||0,name:$('#s_name').value.trim(),root:$('#s_root').value.trim(),
    capacity_gb:$('#s_cap').value,enabled:$('#s_en').checked?'1':'0'};
  const glb=$('#s_glb')&&$('#s_glb').checked;
  if(glb){ p.url='';p.suser='';p.spass=''; }
  else { p.url=$('#s_url').value.trim();p.suser=$('#s_user').value.trim();p.spass=$('#s_pass').value; }
  if($('#s_used'))p.used_gb=$('#s_used').value;
  if(!p.name){toast('名称必填');return;}
  if(!p.root){toast('挂载根目录必填');return;}
  api('admin_storage_save',p).then(j=>{if(j.ok){toast('已保存');renderSto();}else toast(j.error||'保存失败');});
}
function stoOp(id,op){
  if(op==='del'){
    const s=STOS.find(x=>x.id==id)||{};
    if(!confirm('删除存储「'+(s.name||id)+'」？\n\n引用它的用户下次访问会自动分配到其它存储，\n但这个存储上的文件将不再可见（网盘里的文件不会被删除）。'))return;
  }
  api('admin_storage_op',{id,op}).then(j=>{if(j.ok){toast('已更新');renderSto();}else toast(j.error||'操作失败');});
}
function stoTest(id){
  toast('正在测试连接…');
  api('admin_storage_test',{id}).then(j=>{
    if(j.ok)toast('✓ '+(j.msg||'连接正常'));
    else toast(j.error||'连接失败');
  });
}

/* ================= 启动 ================= */
(async function boot(){
  const j=await apig('me');
  if(j.ok&&j.user){
    if(j.user.is_admin){ME=j.user;renderShell();go('stat');return;}
    await api('logout');renderLogin('该账号不是管理员');return;
  }
  renderLogin();
})();
</script>
</body>
</html>
