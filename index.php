<?php
require_once __DIR__ . '/browser-block.php';

/**
 * 用户网盘前端（单页应用）
 * 未登录 → 全屏液态玻璃登录/注册页；已登录 → 文件管理界面（支持右键菜单）。
 * 样式：TailwindCSS + Font Awesome（均已本地自托管，无外网依赖）
 */
require_once __DIR__ . '/inc/core.php';
$siteName     = htmlspecialchars((string)cfg('site_name', SITE_NAME));
$dbOk         = $GLOBALS['DB_OK'];
$mailVerify   = (int)cfg('mail_verify', MAIL_VERIFY);
$registerOpen = (int)cfg('register_open', REGISTER_OPEN);
$olFolder     = ol_folder();
// 登录/注册页背景「液态玻璃」中间的文字（改这里即可换字样）
$brandText    = 'XZ';

// 服务端直接判定登录态：已登录就渲染网盘界面，未登录就渲染登录页。
// 这样首屏不会「先闪一下登录框再切成网盘」，也省掉一次 me 请求。
$me     = $GLOBALS['DB_OK'] ? cur_user() : null;
$meInit = null;
if ($me) {
    $meInit = [
        'id'           => (int)$me['id'],
        'username'     => $me['username'],
        'name'         => $me['name'],
        'is_admin'     => (int)$me['is_admin'],
        'member'       => is_member($me),
        'member_until' => $me['member_until'],
        'package_id'   => $me['package_id'],
    ];
}
$meJson   = json_encode($meInit, JSON_UNESCAPED_UNICODE);
$loggedIn = ($meInit !== null);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" type="image/png" href="assets/favicon.png">
<link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
<title><?= $siteName ?></title>
<link rel="stylesheet" href="assets/vendor/tailwind.css">
<link rel="stylesheet" href="assets/vendor/fontawesome/css/all.min.css">
<style>
  .hide{display:none !important}
  /* 关键布局用原生 CSS 兜住：Tailwind 是运行时异步生成的，
     在它生效前若去初始化背景，容器会被量成 0 尺寸 → 画布错乱/发糊 */
  #authView{position:fixed;inset:0;z-index:100;display:flex;align-items:center;justify-content:center;overflow:hidden}
  #bg{position:absolute;inset:0;overflow:hidden;background:#080d1a}
  #appView{min-height:100vh}
  #appView{min-height:100vh}
  /* ⚠️ 入场动画只能用 opacity，不能用 transform ——
     元素带 transform 时会成为内部 position:fixed 元素的"包含块"，
     底部固定操作栏就会相对整页定位而不是相对屏幕，导致要滑到底才能看到 */
  @keyframes viewIn{from{opacity:0}to{opacity:1}}
  .view-in{animation:viewIn .3s ease both}

  /* ================= 移动端专用布局（与 PC 不同） =================
     手机：顶部精简、工具栏变成底部固定操作栏、主区留出安全区、
           用户操作收进「我的」底部面板（bottom sheet）。 */
  @media (max-width: 639px){
    #actionBar{position:fixed;left:0;right:0;bottom:0;z-index:30;display:flex;gap:2px;margin:0;
      padding:6px 8px calc(6px + env(safe-area-inset-bottom,0px));
      background:rgba(255,255,255,.97);backdrop-filter:blur(14px);
      border-top:1px solid #e6ebf3;box-shadow:0 -8px 26px -18px rgba(15,30,70,.5)}
    #actionBar .ab{flex:1;display:flex;flex-direction:column;align-items:center;justify-content:center;
      gap:3px;padding:7px 2px;border:0;background:transparent;border-radius:12px;
      font-size:11px;line-height:1;color:#5b6675;cursor:pointer;transition:.15s}
    #actionBar .ab i{font-size:18px}
    #actionBar .ab:active{background:#eef3ff;color:#3b6cff}
    #actionBar .ab.pri{color:#3b6cff}
    #searchRow{display:flex;margin-bottom:14px}
    #searchRow .sbox{position:relative;flex:1}
    #searchRow input{width:100%}
    #app{padding-bottom:92px}
    /* 选择操作条在手机上更紧凑 */
    #selBar{padding:10px 12px}
    #selBar .ab2{flex:1;display:flex;flex-direction:column;align-items:center;gap:3px;
      padding:7px 2px;border:0;background:transparent;border-radius:10px;font-size:11px;color:#334155;cursor:pointer}
    #selBar .ab2 i{font-size:17px}
    #selBar .ab2:active{background:#dbe7ff}
    #selBar .ab2.danger{color:#e23b3b}
  }
  @keyframes pop{from{opacity:0;transform:translateY(14px) scale(.98)}to{opacity:1;transform:none}}
  @keyframes drift{from{transform:translate3d(-2%,-1%,0) scale(1.05)}to{transform:translate3d(3%,2%,0) scale(1.15)}}
  @keyframes ctxIn{from{opacity:0;transform:scale(.97)}to{opacity:1;transform:none}}
  #bg canvas{position:absolute;inset:0;width:100%;height:100%;display:block}
  .bg-fallback{position:absolute;inset:-20%;
    background:
      radial-gradient(45% 45% at 18% 22%,rgba(59,108,255,.85),transparent 60%),
      radial-gradient(40% 40% at 82% 30%,rgba(139,92,246,.75),transparent 62%),
      radial-gradient(50% 50% at 55% 88%,rgba(13,148,136,.7),transparent 60%),
      radial-gradient(60% 60% at 50% 50%,#0b1226,#05080f 75%);
    filter:blur(30px);animation:drift 26s ease-in-out infinite alternate}
  .veil{position:absolute;inset:0;background:linear-gradient(180deg,rgba(4,8,18,.25),rgba(4,8,18,.55))}
  /* 细滚动条 */
  .thin::-webkit-scrollbar{width:8px;height:8px}
  .thin::-webkit-scrollbar-thumb{background:rgba(120,135,165,.35);border-radius:8px}
</style>
</head>
<body class="font-sans bg-slate-100 text-slate-800 antialiased">

<!-- ============ 登录 / 注册 ============ -->
<div id="authView" class="<?= $loggedIn ? 'hide ' : '' ?>fixed inset-0 z-[100] flex items-center justify-center overflow-hidden">
  <div id="bg" class="absolute inset-0 overflow-hidden bg-[#080d1a]">
    <div class="bg-fallback"></div><div class="veil"></div>
  </div>

  <div class="relative w-[392px] max-w-[92vw] max-h-[94vh] overflow-auto rounded-3xl p-8
              bg-white/95 backdrop-blur-2xl ring-1 ring-white/60
              shadow-[0_30px_70px_-20px_rgba(2,8,26,.65)]
              animate-[pop_.5s_cubic-bezier(.2,.9,.3,1.2)]">
    <div class="flex items-center gap-3 mb-5">
      <img src="assets/logo.png" alt="" class="w-11 h-11 rounded-xl object-cover shadow-[0_10px_24px_-8px_rgba(59,108,255,.85)]">
      <h1 class="text-lg font-bold m-0"><?= $siteName ?></h1>
    </div>

    <div class="flex bg-slate-100 rounded-xl p-1 mb-4" id="authTabs">
      <button id="tabLogin" class="flex-1 border-0 rounded-lg py-2.5 text-sm font-semibold cursor-pointer
             bg-white text-brand-500 shadow-sm transition" onclick="switchAuth('login')">登录</button>
      <button id="tabReg" class="flex-1 border-0 rounded-lg py-2.5 text-sm font-semibold cursor-pointer
             bg-transparent text-slate-500 transition" onclick="switchAuth('reg')">注册</button>
    </div>

    <form id="authForm" onsubmit="return false">
      <div class="mb-3" data-for="login reg">
        <label class="block text-xs font-semibold text-slate-500 mb-1.5">用户名<span class="text-red-500 ml-0.5" data-req="reg">*</span></label>
        <input id="aUser" autocomplete="username" placeholder="登录用，注册后不可修改"
               class="w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-slate-50 text-sm outline-none
                      focus:border-brand-500 focus:bg-white focus:ring-4 focus:ring-brand-500/15 transition">
      </div>
      <div class="mb-3 hide" data-for="reg">
        <label class="block text-xs font-semibold text-slate-500 mb-1.5">名称（昵称）<span class="text-red-500 ml-0.5">*</span></label>
        <input id="aName" placeholder="显示名称，可随时修改"
               class="w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-slate-50 text-sm outline-none
                      focus:border-brand-500 focus:bg-white focus:ring-4 focus:ring-brand-500/15 transition">
      </div>
      <div class="mb-3 hide" data-for="reg" id="fEmail">
        <label class="block text-xs font-semibold text-slate-500 mb-1.5">邮箱<span class="text-red-500 ml-0.5">*</span></label>
        <input id="aEmail" type="email" autocomplete="email" placeholder="用于接收注册验证码"
               class="w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-slate-50 text-sm outline-none
                      focus:border-brand-500 focus:bg-white focus:ring-4 focus:ring-brand-500/15 transition">
      </div>
      <div class="mb-3 hide" data-for="reg" id="fCode">
        <label class="block text-xs font-semibold text-slate-500 mb-1.5">邮箱验证码<span class="text-red-500 ml-0.5">*</span></label>
        <div class="flex gap-2">
          <input id="aCode" inputmode="numeric" maxlength="6" placeholder="6 位验证码"
                 class="flex-1 px-3 py-2.5 rounded-xl border border-slate-200 bg-slate-50 text-sm outline-none
                        focus:border-brand-500 focus:bg-white focus:ring-4 focus:ring-brand-500/15 transition">
          <button type="button" id="codeBtn" onclick="sendCode()"
                  class="px-3.5 rounded-xl border border-brand-200 bg-white text-brand-500 text-[13px] font-semibold
                         whitespace-nowrap cursor-pointer hover:bg-brand-50 transition
                         disabled:text-slate-400 disabled:border-slate-200 disabled:bg-slate-50 disabled:cursor-not-allowed">获取验证码</button>
        </div>
      </div>
      <div class="mb-3" data-for="login reg">
        <label class="block text-xs font-semibold text-slate-500 mb-1.5">密码<span class="text-red-500 ml-0.5">*</span></label>
        <input id="aPass" type="password" autocomplete="current-password" placeholder="至少 6 位"
               class="w-full px-3 py-2.5 rounded-xl border border-slate-200 bg-slate-50 text-sm outline-none
                      focus:border-brand-500 focus:bg-white focus:ring-4 focus:ring-brand-500/15 transition">
      </div>
      <button class="w-full mt-1.5 py-3 rounded-xl border-0 text-white text-[15px] font-bold cursor-pointer
                     bg-gradient-to-br from-brand-500 to-accent-500
                     shadow-[0_12px_26px_-10px_rgba(59,108,255,.85)] hover:brightness-[1.07] transition
                     disabled:opacity-60 disabled:cursor-not-allowed" id="authBtn" onclick="doAuth()">登录</button>
      <div class="text-red-500 text-[13px] mt-2.5 min-h-[18px]" id="authErr"></div>
    </form>
    <div class="mt-3.5 text-center text-xs text-slate-400" id="authFoot"></div>
  </div>
</div>

<!-- ============ 网盘主界面 ============ -->
<div id="appView" class="<?= $loggedIn ? 'view-in ' : 'hide ' ?>min-h-screen">
  <header class="sticky top-0 z-20 flex items-center gap-3 px-5 py-3 bg-white/90 backdrop-blur-md border-b border-slate-200">
    <div class="flex items-center gap-2.5 font-extrabold text-[17px]">
      <img src="assets/logo.png" alt="" class="w-8 h-8 rounded-[10px] object-cover shadow-[0_8px_18px_-8px_rgba(59,108,255,.9)]">
      <span id="brand"><?= $siteName ?></span>
    </div>
    <div class="flex-1"></div>
    <span id="userBox"></span>
  </header>

  <main id="app" class="max-w-[1080px] mx-auto px-4 my-5"><div class="py-14 text-center text-slate-400">加载中…</div></main>
</div>

<!-- 弹层 -->
<div id="genMask" class="hide fixed inset-0 z-[150] items-center justify-center bg-slate-900/50 backdrop-blur-sm p-4">
  <div id="genPanel" class="w-[400px] max-w-[94vw] bg-white rounded-2xl p-6 shadow-[0_30px_60px_-20px_rgba(10,25,60,.5)]"></div>
</div>
<!-- 表单弹层：手机上从底部滑出（bottom sheet），替代浏览器原生 prompt() -->
<div id="formMask" class="hide fixed inset-0 z-[160] flex items-end sm:items-center justify-center bg-slate-900/50 backdrop-blur-sm">
  <div id="formPanel" class="w-full sm:w-[430px] max-w-full max-h-[92vh] overflow-auto thin bg-white rounded-t-3xl sm:rounded-2xl px-6 pt-5 pb-8 sm:pb-6 shadow-[0_-20px_60px_-20px_rgba(10,25,60,.5)] sm:shadow-[0_30px_60px_-20px_rgba(10,25,60,.5)]"></div>
</div>

<!-- 右键菜单 -->
<div id="ctxMenu" class="hide fixed z-[300] min-w-[178px] bg-white border border-slate-200 rounded-xl shadow-[0_22px_48px_-18px_rgba(15,30,70,.5)] p-1.5 text-[13.5px]"></div>

<div id="toast" class="fixed left-1/2 top-4 -translate-x-1/2 z-[999] px-4 py-2.5 rounded-xl bg-slate-900 text-white text-[13px]
     opacity-0 transition-opacity duration-200 pointer-events-none shadow-lg"></div>

<!-- 上传进度（右下角悬浮卡） -->
<div id="upBox" class="hide fixed right-4 bottom-4 z-[500] w-[300px] max-w-[92vw] bg-white border border-slate-200
     rounded-2xl shadow-[0_24px_50px_-18px_rgba(10,25,60,.55)] p-4">
  <div class="flex items-center gap-2 mb-2">
    <i class="fa-solid fa-cloud-arrow-up text-brand-500"></i>
    <span id="upName" class="flex-1 min-w-0 truncate text-[13px] font-semibold text-slate-700"></span>
    <span id="upPct" class="text-[12px] text-slate-400 tabular-nums">0%</span>
  </div>
  <div class="h-2 rounded-full bg-slate-100 overflow-hidden">
    <div id="upBar" class="h-full w-0 rounded-full bg-gradient-to-r from-brand-500 to-accent-500 transition-all duration-150"></div>
  </div>
  <div id="upMeta" class="text-[11.5px] text-slate-400 mt-1.5">准备上传…</div>
</div>

<script src="assets/fluidglass.js"></script>
<script>
const API='api.php?act=';
// 分享链接前缀（适配应用位于站点根或子目录两种情况）
const SHARE_BASE=location.origin+location.pathname.replace(/[^\/]*$/,'')+'share.php?t=';
// 服务端注入的当前用户（null = 未登录）。有值就直接进网盘，不再请求 me。
const ME_INIT=<?= $meJson ?>;
const SITE=<?= json_encode($siteName, JSON_UNESCAPED_UNICODE) ?>;
const BRAND_TEXT=<?= json_encode($brandText, JSON_UNESCAPED_UNICODE) ?>;
const MAIL_VERIFY=<?= $mailVerify ?>;
const REGISTER_OPEN=<?= $registerOpen ?>;
const DB_OK=<?= $dbOk ? 'true' : 'false' ?>;
let USER=null,CUR='',ITEMS=[],SEL=new Set(),AUTH_MODE='login',CODE_TIMER=0,FG=null,CTX_X=0,CTX_Y=0;

const $=s=>document.querySelector(s);
function show(el){el.classList.remove('hide');}
function hide(el){el.classList.add('hide');}
function toast(m){
  const t=$('#toast');t.textContent=m;t.classList.remove('opacity-0');
  clearTimeout(t._t);t._t=setTimeout(()=>t.classList.add('opacity-0'),2400);
}
function esc(s){return (s==null?'':String(s)).replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));}

/** 统一解析响应：失败时把原始内容片段带回来，便于定位问题（而不是只报「返回非 JSON」） */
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
async function api(act,opts={}){
  const fd=new FormData();
  if(opts.params)for(const k in opts.params){const v=opts.params[k];if(Array.isArray(v))v.forEach(x=>fd.append(k+'[]',x));else fd.append(k,v);}
  let j;
  try{ j=await readJson(await fetch(API+act,{method:opts.method||'POST',body:fd})); }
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

/* ---------- 文件图标（Font Awesome） ---------- */
const EXT_ICON={
  png:['fa-file-image','text-emerald-500'],jpg:['fa-file-image','text-emerald-500'],
  jpeg:['fa-file-image','text-emerald-500'],gif:['fa-file-image','text-emerald-500'],
  webp:['fa-file-image','text-emerald-500'],bmp:['fa-file-image','text-emerald-500'],
  svg:['fa-file-image','text-emerald-500'],
  mp4:['fa-file-video','text-rose-500'],webm:['fa-file-video','text-rose-500'],
  mov:['fa-file-video','text-rose-500'],mkv:['fa-file-video','text-rose-500'],
  mp3:['fa-file-audio','text-amber-500'],wav:['fa-file-audio','text-amber-500'],ogg:['fa-file-audio','text-amber-500'],
  pdf:['fa-file-pdf','text-red-500'],
  doc:['fa-file-word','text-blue-500'],docx:['fa-file-word','text-blue-500'],
  xls:['fa-file-excel','text-green-600'],xlsx:['fa-file-excel','text-green-600'],csv:['fa-file-csv','text-green-600'],
  ppt:['fa-file-powerpoint','text-orange-500'],pptx:['fa-file-powerpoint','text-orange-500'],
  zip:['fa-file-zipper','text-violet-500'],rar:['fa-file-zipper','text-violet-500'],'7z':['fa-file-zipper','text-violet-500'],
  js:['fa-file-code','text-sky-500'],css:['fa-file-code','text-sky-500'],html:['fa-file-code','text-sky-500'],
  json:['fa-file-code','text-sky-500'],xml:['fa-file-code','text-sky-500'],
  txt:['fa-file-lines','text-slate-500'],md:['fa-file-lines','text-slate-500'],log:['fa-file-lines','text-slate-500']
};
function fileIcon(name,isDir){
  if(isDir)return '<i class="fa-solid fa-folder text-amber-400"></i>';
  const e=(name.split('.').pop()||'').toLowerCase();
  const v=EXT_ICON[e]||['fa-file','text-slate-400'];
  return '<i class="fa-solid '+v[0]+' '+v[1]+'"></i>';
}
function ext(name){return (name.split('.').pop()||'').toLowerCase();}
function fmtSize(b){b=Number(b)||0;const u=['B','KB','MB','GB','TB'];let i=0;while(b>=1024&&i<4){b/=1024;i++;}return b.toFixed(2)+' '+u[i];}

/* ---------- 背景 ---------- */
function initBg(){
  const reduced=window.matchMedia&&window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  if(reduced||!window.FluidGlass)return;
  try{
    FG=FluidGlass.init($('#bg'),{
      maskText:BRAND_TEXT,
      palette:{bgcolor:[0.035,0.05,0.11],circlecolor1:[0.16,0.40,0.98],circlecolor2:[0.47,0.27,0.96],circlecolor3:[0.05,0.70,0.70]},
      glassColor:[1,1,1],shadowFactor:0.06,brightFactor:0.05
    });
  }catch(e){FG=null;}
}

/* ---------- 鉴权 ---------- */
function switchAuth(mode){
  AUTH_MODE=mode;
  const on='bg-white text-brand-500 shadow-sm', off='bg-transparent text-slate-500';
  $('#tabLogin').className='flex-1 border-0 rounded-lg py-2.5 text-sm font-semibold cursor-pointer transition '+((mode==='login')?on:off);
  $('#tabReg').className='flex-1 border-0 rounded-lg py-2.5 text-sm font-semibold cursor-pointer transition '+((mode==='reg')?on:off);
  document.querySelectorAll('#authForm [data-for]').forEach(f=>{
    if(f.dataset.for.split(' ').indexOf(mode)<0) hide(f); else show(f);
  });
  document.querySelectorAll('.req[data-req]').forEach(el=>{
    el.style.display=(mode==='reg')?'inline':'none';
  });
  if(!MAIL_VERIFY){hide($('#fEmail'));hide($('#fCode'));}
  $('#authBtn').textContent=mode==='login'?'登录':'注册';
  $('#authErr').textContent='';
  $('#aPass').setAttribute('autocomplete',mode==='login'?'current-password':'new-password');
}
function showAuth(){
  hide($('#appView')); show($('#authView'));
  if(!FG)initBg();
}
function hideAuth(){
  hide($('#authView'));
  const av=$('#appView');
  show(av);
  // 重启动画，让登录 → 网盘的切换是淡入而不是硬跳
  av.classList.remove('view-in');
  void av.offsetWidth;
  av.classList.add('view-in');
  if(FG&&FG.destroy){FG.destroy();FG=null;}
}
function footNote(){
  const h=[];
  if(!DB_OK)h.push('⚠️ 数据库未连接，请先运行 install.php');
  h.push('注册即代表同意合理使用，请勿存放违规内容');
  $('#authFoot').textContent=h.join(' · ');
}
async function sendCode(){
  const email=$('#aEmail').value.trim();
  if(!email){toast('请先填写邮箱');return;}
  if(!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)){toast('邮箱格式不正确');return;}
  const btn=$('#codeBtn');btn.disabled=true;btn.textContent='发送中…';
  const j=await api('send_code',{params:{email}});
  if(j.ok){
    toast(j.msg||'验证码已发送');
    let n=60;btn.textContent=n+'s 后重发';
    clearInterval(CODE_TIMER);
    CODE_TIMER=setInterval(()=>{n--;if(n<=0){clearInterval(CODE_TIMER);btn.disabled=false;btn.textContent='获取验证码';}else btn.textContent=n+'s 后重发';},1000);
  }else{
    btn.disabled=false;btn.textContent='获取验证码';
  }
}
async function doAuth(){
  const err=$('#authErr');err.textContent='';
  const u=$('#aUser').value.trim(),p=$('#aPass').value;
  if(!u){err.textContent='请填写用户名';return;}
  if(!p){err.textContent='请填写密码';return;}
  if(AUTH_MODE==='reg'){
    const name=$('#aName').value.trim();
    if(!name){err.textContent='请填写名称（昵称）';return;}
    if(MAIL_VERIFY){
      const em=$('#aEmail').value.trim();
      if(!em){err.textContent='请填写邮箱';return;}
      if(!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(em)){err.textContent='邮箱格式不正确';return;}
      if(!$('#aCode').value.trim()){err.textContent='请填写邮箱验证码';return;}
    }
  }
  const btn=$('#authBtn');btn.disabled=true;
  let j;
  if(AUTH_MODE==='login'){
    j=await api('login',{params:{username:u,password:p}});
  }else{
    const params={username:u,password:p,name:$('#aName').value.trim()};
    if(MAIL_VERIFY){params.email=$('#aEmail').value.trim();params.code=$('#aCode').value.trim();}
    j=await api('register',{params});
  }
  btn.disabled=false;
  if(j.ok){USER=j.user;hideAuth();renderUser();await load();}
  else err.textContent=j.error||'操作失败';
}
async function logout(){await api('logout');USER=null;SEL.clear();ITEMS=[];$('#app').innerHTML='';showAuth();}

function renderUser(){
  const box=$('#userBox');box.innerHTML='';
  if(!USER)return;
  const vip=USER.member
    ?'<span class="inline-block px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-amber-50 text-amber-600"><i class="fa-solid fa-crown mr-1"></i>会员</span>'
    :'<span class="inline-block px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-brand-50 text-brand-500">普通</span>';
  box.innerHTML=`<span class="text-[13px] mr-2.5 align-middle">${esc(USER.name)}</span>${vip}`;

  // 桌面：顶栏一排按钮
  const btns=document.createElement('span');
  btns.className='hidden sm:inline-flex gap-1.5 ml-2 align-middle';
  const mk=(icon,label,fn)=>{
    const b=document.createElement('button');
    b.className='inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white text-slate-600 text-[12.5px] cursor-pointer hover:bg-slate-50 transition';
    b.innerHTML='<i class="fa-solid '+icon+'"></i>'+(label?'<span>'+label+'</span>':'');
    b.onclick=fn;btns.appendChild(b);return b;
  };
  if(USER.is_admin)mk('fa-gear','后台',()=>location.href='admin/');
  mk('fa-share-nodes','我的分享',myShares);
  mk('fa-ticket','兑换',redeemBox);
  mk('fa-pen','改名',renameSelf);
  mk('fa-right-from-bracket','退出',logout);
  box.appendChild(btns);

  // 手机：顶栏只留一个「我的」入口，具体操作收进底部面板
  const mob=document.createElement('button');
  mob.className='sm:hidden inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-slate-200 bg-white text-slate-600 text-[12.5px] cursor-pointer ml-2 align-middle';
  mob.innerHTML='<i class="fa-solid fa-user"></i>我的';
  mob.onclick=userSheet;
  box.appendChild(mob);
}

/* ---------- 「我的」面板（手机端把用户操作收进来） ---------- */
function userSheet(){
  const rows=[
    {icon:'fa-share-nodes',label:'我的分享',fn:myShares},
    {icon:'fa-ticket',label:'兑换会员',fn:redeemBox},
    {icon:'fa-pen',label:'修改昵称',fn:renameSelf},
    {icon:'fa-gear',label:'后台管理',fn:()=>location.href='admin/',show:!!USER.is_admin},
    {icon:'fa-right-from-bracket',label:'退出登录',fn:logout,danger:true}
  ].filter(r=>r.show!==false);
  $('#formPanel').innerHTML=`
    <div class="sm:hidden w-10 h-1 rounded-full bg-slate-200 mx-auto mb-4"></div>
    <div class="flex items-center gap-3 mb-4">
      <div class="shrink-0 rounded-xl bg-gradient-to-br from-brand-500 to-accent-500 text-white flex items-center justify-center text-lg"
           style="width:44px;height:44px"><i class="fa-solid fa-user"></i></div>
      <div class="min-w-0">
        <div class="font-bold truncate">${esc(USER.name)}</div>
        <div class="text-[12px] text-slate-400 truncate">@${esc(USER.username)}${
          USER.member?' · 会员至 '+esc(String(USER.member_until||'').slice(0,10)):''}</div>
      </div>
    </div>
    <div class="space-y-1.5">
      ${rows.map((r,i)=>`<button data-i="${i}" class="w-full flex items-center gap-3 px-3.5 py-3.5 sm:py-3 border border-slate-200 bg-white rounded-xl text-left text-sm cursor-pointer hover:bg-slate-50 transition ${r.danger?'text-red-500':''}">
        <i class="fa-solid ${r.icon} w-4 text-center ${r.danger?'':'text-brand-500'}"></i>
        <span class="flex-1">${esc(r.label)}</span>
        <i class="fa-solid fa-chevron-right text-slate-300 text-xs"></i></button>`).join('')}
    </div>
    <button class="${BTN} w-full justify-center py-3 mt-3" onclick="hideForm()">取消</button>`;
  show($('#formMask'));
  $('#formPanel').querySelectorAll('button[data-i]').forEach(b=>{
    b.onclick=()=>{const r=rows[+b.dataset.i];hideForm();if(r)r.fn();};
  });
}

/* ---------- 文件列表 ---------- */
async function load(){
  if(!USER)return;
  const j=await apig('list',{path:CUR});
  if(!j.ok)return;
  ITEMS=j.items||[];SEL.clear();render();
}
const BTN='inline-flex items-center gap-1.5 px-3 py-2 rounded-lg border border-slate-200 bg-white text-slate-700 text-[13px] cursor-pointer hover:bg-slate-50 transition';
const BTN_P='inline-flex items-center gap-1.5 px-3 py-2 rounded-lg border-0 bg-gradient-to-br from-brand-500 to-accent-500 text-white text-[13px] cursor-pointer shadow-[0_8px_18px_-8px_rgba(59,108,255,.8)] hover:brightness-105 transition';
const BTN_D='inline-flex items-center gap-1.5 px-3 py-2 rounded-lg border border-red-200 bg-white text-red-500 text-[13px] cursor-pointer hover:bg-red-50 transition';

function render(){
  const app=$('#app');app.innerHTML='';
  // 操作栏 + 搜索：桌面在同一条线上（左工具栏 / 右搜索）
  // 手机：操作栏固定在底部（见 <style> 媒体查询），搜索独占一行
  const wrap=document.createElement('div');
  wrap.className='sm:flex sm:items-center sm:justify-between sm:gap-2 sm:mb-3.5';

  const bar=document.createElement('div');
  bar.id='actionBar';
  bar.className='flex flex-wrap items-center gap-2';
  bar.innerHTML=`<button class="ab ${BTN_P}" id="tUp"><i class="fa-solid fa-cloud-arrow-up"></i><span>上传</span></button>
    <button class="ab ${BTN}" id="tMkdir"><i class="fa-solid fa-folder-plus"></i><span>新建文件夹</span></button>
    <button class="ab ${BTN}" id="tRefresh"><i class="fa-solid fa-rotate"></i><span>刷新</span></button>
    <button class="ab ${BTN} sm:hidden" id="tMe"><i class="fa-solid fa-user"></i><span>我的</span></button>`;
  wrap.appendChild(bar);

  const srow=document.createElement('div');
  srow.id='searchRow';
  srow.innerHTML=`<div class="sbox relative">
      <i class="fa-solid fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-xs"></i>
      <input id="qBox" type="text" placeholder="搜索文件名…" class="sm:w-[200px] pl-8 pr-3 py-2.5 sm:py-2 rounded-lg border border-slate-200 bg-white text-[15px] sm:text-[13px] outline-none focus:border-brand-500 focus:ring-4 focus:ring-brand-500/15 transition">
    </div>`;
  wrap.appendChild(srow);
  app.appendChild(wrap);

  // 选择操作条：勾选文件（左侧勾选框）后才出现；
  // 同样的操作也可以右键 / 点每行最右的 ⋯ 唤出
  const selBar=document.createElement('div');
  selBar.id='selBar';
  selBar.className='hide flex flex-wrap items-center gap-2 mb-3.5 px-3 py-2 rounded-xl bg-brand-50 ring-1 ring-brand-200';
  app.appendChild(selBar);

  const fi=document.createElement('input');fi.type='file';fi.id='fileInput';fi.style.display='none';
  fi.onchange=()=>{if(fi.files[0])doUpload(fi.files[0]);};
  app.appendChild(fi);

  const cr=document.createElement('div');cr.className='text-[13px] text-slate-500 mb-2.5';
  const root=document.createElement('a');root.className='text-brand-500 cursor-pointer no-underline hover:underline';
  root.textContent='我的网盘';root.onclick=()=>{CUR='';load();};cr.appendChild(root);
  if(CUR){CUR.split('/').filter(Boolean).forEach((seg,i,arr)=>{
    cr.appendChild(document.createTextNode(' / '));
    const a=document.createElement('a');a.className='text-brand-500 cursor-pointer no-underline hover:underline';
    a.textContent=seg;const p=arr.slice(0,i+1).join('/');
    a.onclick=()=>{CUR=p;load();};cr.appendChild(a);
  });}
  app.appendChild(cr);

  const grid=document.createElement('div');
  grid.className='bg-white border border-slate-200 rounded-2xl overflow-hidden shadow-[0_14px_40px_-30px_rgba(20,40,90,.6)]';
  grid.oncontextmenu=e=>{
    if(e.target.closest('[data-row]'))return;
    e.preventDefault();CTX_X=e.clientX;CTX_Y=e.clientY;
    showCtx(CTX_X,CTX_Y,[
      {icon:'fa-cloud-arrow-up',label:'上传文件',fn:()=>$('#fileInput').click()},
      {icon:'fa-folder-plus',label:'新建文件夹',fn:mkdirBox},
      '-',
      {icon:'fa-check-double',label:'全选',fn:selectAll},
      {icon:'fa-rotate',label:'刷新',fn:load},
      {icon:'fa-share-nodes',label:'我的分享',fn:myShares}
    ],CUR?('当前：'+CUR):'我的网盘');
  };
  if(!ITEMS.length){
    const e=document.createElement('div');e.className='py-14 text-center text-slate-400';
    e.innerHTML='<i class="fa-regular fa-folder-open text-3xl block mb-3 opacity-50"></i>空空如也，上传点东西吧';
    grid.appendChild(e);
  }
  ITEMS.forEach(it=>{
    const r=document.createElement('div');
    r.className='flex items-center gap-3 px-4 py-2.5 border-b border-slate-100 last:border-b-0 text-sm hover:bg-slate-50 transition';
    r.dataset.row=it.path;
    const pick=document.createElement('input');pick.type='checkbox';
    pick.className='w-4 h-4 accent-brand-500 shrink-0 cursor-pointer';
    pick.onchange=()=>{if(pick.checked)SEL.add(it.path);else SEL.delete(it.path);syncPicks();};
    PICK_EL[it.path]=pick;r.appendChild(pick);

    const ic=document.createElement('div');
    ic.className='shrink-0 flex items-center justify-center rounded-[10px] bg-gradient-to-br from-slate-50 to-brand-50 text-[15px]';
    ic.style.width='34px';ic.style.height='34px';
    ic.innerHTML=fileIcon(it.name,it.isDir);r.appendChild(ic);

    const nm=document.createElement('div');
    nm.className='flex-1 min-w-0 cursor-pointer break-all';
    nm.textContent=it.name;nm.onclick=()=>openItem(it);r.appendChild(nm);

    const mt=document.createElement('div');
    mt.className='hidden sm:block text-slate-400 text-xs w-[132px] text-right shrink-0';
    mt.textContent=(it.isDir?'':fmtSize(it.size))+(it.mtime?' · '+new Date(it.mtime*1000).toLocaleDateString():'');
    r.appendChild(mt);

    // 「⋯」按钮：手机上没有右键，用它唤出同样的操作菜单
    const more=document.createElement('button');
    more.className='shrink-0 w-9 h-9 flex items-center justify-center rounded-lg border-0 bg-transparent text-slate-400 cursor-pointer hover:bg-slate-100 hover:text-brand-500 transition';
    more.innerHTML='<i class="fa-solid fa-ellipsis-vertical"></i>';
    more.onclick=e=>{
      e.stopPropagation();
      const box=more.getBoundingClientRect();
      CTX_X=Math.min(box.right-4,window.innerWidth-8);
      CTX_Y=box.bottom;
      ctxForItem(it);
    };
    r.appendChild(more);

    r.oncontextmenu=e=>{
      e.preventDefault();e.stopPropagation();CTX_X=e.clientX;CTX_Y=e.clientY;
      ctxForItem(it);
    };
    grid.appendChild(r);
  });
  app.appendChild(grid);

  // ---- 事件绑定放在最后：即使这里出错，也不会影响上面的列表渲染 ----
  const tUp=$('#tUp');      if(tUp)tUp.onclick=()=>$('#fileInput').click();
  const tMk=$('#tMkdir');   if(tMk)tMk.onclick=mkdirBox;
  const tRf=$('#tRefresh'); if(tRf)tRf.onclick=load;
  const tMe=$('#tMe');      if(tMe)tMe.onclick=userSheet;
  const qb=$('#qBox');      if(qb)qb.onkeydown=e=>{if(e.key==='Enter')doSearch(e.target.value);};

  apig('space').then(j=>{
    if(!j.ok)return;
    const c=document.createElement('div');c.className='text-[13px] text-slate-500 mt-2.5';
    const pct=j.quota>0?Math.min(100,Math.round(j.used/j.quota*100)):0;
    // 数据分布在多个网盘上时，把每个盘的用量也列出来
    const stoTxt=(j.storages&&j.storages.length>1)
      ? '<div class="text-[11.5px] text-slate-400 mt-1">'+j.storages.map(s=>esc(s.name)+' '+esc(s.used_fmt)).join(' · ')+'</div>'
      : '';
    c.innerHTML=`<div class="flex items-center gap-2"><i class="fa-solid fa-hard-drive"></i>
      已用 ${j.used_fmt} / ${j.quota_fmt}${j.member?'（会员）':'（免费用户）'}</div>${stoTxt}
      <div class="h-1.5 bg-slate-200 rounded-full mt-1.5 overflow-hidden max-w-[320px]">
        <div class="h-full rounded-full bg-gradient-to-r from-brand-500 to-accent-500" style="width:${pct}%"></div></div>`;
    app.appendChild(c);
  });
}
let PICK_EL={};
function syncPicks(){
  for(const p in PICK_EL)PICK_EL[p].checked=SEL.has(p);
  document.querySelectorAll('[data-row]').forEach(el=>{
    el.classList.toggle('bg-brand-50', SEL.has(el.dataset.row));
  });
  renderSelBar();
}
/** 勾选后出现的操作条（右键 / ⋯ 菜单提供同一组操作） */
function renderSelBar(){
  const bar=$('#selBar');if(!bar)return;
  const n=SEL.size;
  if(!n){hide(bar);return;}
  const dis=(n===1)?'':'disabled style="opacity:.45;cursor:not-allowed"';
  bar.innerHTML=`<span class="text-[13px] font-bold text-brand-600 flex items-center gap-1.5">
      <i class="fa-solid fa-circle-check"></i>已选 ${n} 项</span>
    <button class="${BTN}" data-a="download" ${dis}><i class="fa-solid fa-download"></i><span class="hidden sm:inline">下载</span></button>
    <button class="${BTN}" data-a="move"><i class="fa-solid fa-truck-ramp-box"></i><span class="hidden sm:inline">移动</span></button>
    <button class="${BTN}" data-a="copy"><i class="fa-solid fa-copy"></i><span class="hidden sm:inline">复制</span></button>
    <button class="${BTN}" data-a="share" ${dis}><i class="fa-solid fa-share-nodes"></i><span class="hidden sm:inline">分享</span></button>
    <button class="${BTN}" data-a="rename" ${dis}><i class="fa-solid fa-pen"></i><span class="hidden sm:inline">重命名</span></button>
    <button class="${BTN_D}" data-a="delete"><i class="fa-solid fa-trash"></i><span class="hidden sm:inline">删除</span></button>
    <div class="flex-1"></div>
    <button class="${BTN}" data-a="clear"><i class="fa-solid fa-xmark"></i>取消</button>`;
  show(bar);
  bar.querySelectorAll('button[data-a]').forEach(b=>{
    if(b.disabled)return;
    b.onclick=()=>selAction(b.dataset.a);
  });
}
function selAction(a){
  if(a==='clear'){SEL.clear();syncPicks();return;}
  if(a==='download'){const it=ITEMS.find(x=>x.path===[...SEL][0]);if(it)downloadItem(it);return;}
  if(a==='move')return moveBox();
  if(a==='copy')return copyToBox();
  if(a==='share')return shareBox();
  if(a==='rename')return renameBox();
  if(a==='delete')return delSel();
}
function selectAll(){
  const all=ITEMS.length>0&&ITEMS.every(it=>SEL.has(it.path));
  ITEMS.forEach(it=>all?SEL.delete(it.path):SEL.add(it.path));
  syncPicks();
}
function openItem(it){if(it.isDir){CUR=(CUR?CUR+'/':'')+it.name;load();}else downloadItem(it);}

/* ---------- 右键菜单 ---------- */
function showCtx(x,y,items,title){
  const m=$('#ctxMenu');
  m.innerHTML=(title?`<div class="px-3 py-1.5 text-[11.5px] font-semibold text-slate-400 truncate max-w-[200px]">${esc(title)}</div>`:'')+
    items.map((it,i)=>it==='-'?'<div class="h-px bg-slate-100 my-1.5 mx-2"></div>':
      `<button data-i="${i}" class="flex items-center gap-2.5 w-full px-3 py-2 rounded-lg border-0 bg-transparent text-left cursor-pointer text-[13.5px] transition
        ${it.danger?'text-red-500 hover:bg-red-50':'text-slate-700 hover:bg-brand-50 hover:text-brand-500'}">
        <i class="fa-solid ${it.icon||'fa-circle'} w-4 text-center"></i><span>${esc(it.label)}</span></button>`).join('');
  show(m);
  const r=m.getBoundingClientRect();
  m.style.left=Math.max(8,Math.min(x,window.innerWidth-r.width-8))+'px';
  m.style.top=Math.max(8,Math.min(y,window.innerHeight-r.height-8))+'px';
  m.querySelectorAll('button').forEach(b=>{
    b.onclick=()=>{const it=items[+b.dataset.i];hideCtx();if(it&&it.fn)it.fn();};
  });
}
function hideCtx(){$('#ctxMenu').classList.add('hide');}
document.addEventListener('click',hideCtx);
document.addEventListener('contextmenu',e=>{if(!e.target.closest('#ctxMenu'))hideCtx();});
window.addEventListener('resize',hideCtx);
window.addEventListener('scroll',hideCtx,true);
document.addEventListener('keydown',e=>{
  if(e.key==='Escape'){hideCtx();hideGen();hideForm();}
});

/* 点弹层外面的空白（遮罩）就关闭 —— 手机和电脑都适用。
   只在「按下」和「松开」都落在遮罩上时才关，避免从面板里拖出来误关。 */
[['genMask','hideGen'],['formMask','hideForm']].forEach(([id,fn])=>{
  const m=document.getElementById(id);
  if(!m)return;
  let onMask=false;
  m.addEventListener('mousedown',e=>{ onMask=(e.target===m); });
  m.addEventListener('touchstart',e=>{ onMask=(e.target===m); },{passive:true});
  m.addEventListener('click',e=>{
    if(onMask&&e.target===m&&typeof window[fn]==='function') window[fn]();
    onMask=false;
  });
});
/**
 * 单个文件的操作菜单（右键 / 每行 ⋯ 都走这里）。
 * 关键：默认【不改动选择状态】，所以不会顺带弹出上方的选择操作条；
 * 只有当它正好在多选里时才显示批量操作。
 */
function ctxForItem(it){
  if(SEL.has(it.path)&&SEL.size>1){
    const paths=[...SEL];
    showCtx(CTX_X,CTX_Y,[
      {icon:'fa-truck-ramp-box',label:`移动这 ${paths.length} 项到…`,fn:moveBox},
      {icon:'fa-trash',label:`删除这 ${paths.length} 项`,danger:true,fn:delSel},
      '-',
      {icon:'fa-share-nodes',label:'分享（仅支持单个）',fn:()=>toast('分享请只勾选一个文件/文件夹')}
    ],`已选 ${paths.length} 项`);
    return;
  }
  const items=[it.isDir
    ?{icon:'fa-folder-open',label:'打开',fn:()=>openItem(it)}
    :{icon:'fa-download',label:'下载',fn:()=>downloadItem(it)}];
  items.push('-');
  items.push({icon:'fa-pen',label:'重命名',fn:()=>selectThen(it,renameBox)});
  items.push({icon:'fa-truck-ramp-box',label:'移动到…',fn:()=>selectThen(it,moveBox)});
  items.push({icon:'fa-copy',label:'复制到…',fn:()=>selectThen(it,copyToBox)});
  items.push({icon:'fa-share-nodes',label:'创建分享链接',fn:()=>selectThen(it,shareBox)});
  items.push('-');
  items.push({icon:'fa-trash',label:'删除',danger:true,fn:()=>selectThen(it,delSel)});
  showCtx(CTX_X,CTX_Y,items,it.name);
}
/** 这些动作本身依赖 SEL（只能操作已勾选项），所以在执行前才把目标设为它 */
function selectThen(it,fn){
  if(!SEL.has(it.path)){SEL.clear();SEL.add(it.path);syncPicks();}
  fn();
}
function downloadItem(it){
  const a=document.createElement('a');
  a.href=API+'download&path='+encodeURIComponent(it.path);
  document.body.appendChild(a);a.click();a.remove();
}

/* ---------- 操作 ---------- */
/* 上传进度：XHR upload.onprogress（fetch 拿不到上传进度），右下角悬浮卡显示
   百分比 / 已传大小 / 实时速度；传完自动消失。 */
function fmtSizeJS(b){
  b=+b||0;const u=['B','KB','MB','GB','TB'];let i=0;
  while(b>=1024&&i<4){b/=1024;i++;}
  return (i===0?b:(b>=100?Math.round(b):+b.toFixed(1)))+' '+u[i];
}
function upShow(name){
  $('#upName').textContent=name;
  $('#upMeta').textContent='准备上传…';
  upSet(0);
  show($('#upBox'));
}
function upSet(p){
  p=Math.min(100,Math.max(0,p));
  $('#upBar').style.width=p+'%';
  $('#upPct').textContent=Math.round(p)+'%';
}
function upHide(){ hide($('#upBox')); upSet(0); }
function doUpload(file){
  const fd=new FormData();fd.append('path',CUR);fd.append('file',file);
  upShow(file.name);
  const t0=Date.now();
  const xhr=new XMLHttpRequest();
  xhr.open('POST',API+'upload');
  xhr.upload.onprogress=e=>{
    if(!e.lengthComputable)return;
    upSet(e.loaded/e.total*100);
    const secs=(Date.now()-t0)/1000;
    const sp=secs>0.2?e.loaded/secs:0;
    $('#upMeta').textContent=fmtSizeJS(e.loaded)+' / '+fmtSizeJS(e.total)
      +(sp?(' · '+fmtSizeJS(sp)+'/s'):'');
  };
  xhr.onload=()=>{
    upHide();
    let j={};try{ j=JSON.parse(xhr.responseText); }catch(err){}
    if(j.ok){ toast('已上传 '+j.name+(j.storage?('（'+j.storage+'）'):'')); load(); }
    else toast((j&&j.error)||('上传失败（HTTP '+xhr.status+'）'));
  };
  xhr.onerror=()=>{ upHide(); toast('上传失败：网络错误'); };
  xhr.send(fd);
}
function mkdirBox(){
  formModal({title:'新建文件夹',icon:'fa-folder-plus',submitText:'创建',
    fields:[{key:'name',label:'文件夹名称',required:true,placeholder:'例如：照片'}],
    onSubmit:v=>{hideForm();api('mkdir',{params:{path:CUR,name:v.name}}).then(load);}});
}
function renameSelf(){
  formModal({title:'修改昵称',icon:'fa-user-pen',submitText:'保存',hint:'用户名不可修改，昵称随时可以改。',
    fields:[{key:'name',label:'昵称',required:true,value:USER.name}],
    onSubmit:v=>{hideForm();api('profile',{params:{name:v.name}}).then(j=>{if(j.ok){USER=j.user;renderUser();toast('已更新');}});}});
}
function renameBox(){
  if(SEL.size!==1)return toast('请先勾选一个文件');
  const cur=[...SEL][0];
  formModal({title:'重命名',icon:'fa-pen',submitText:'保存',
    fields:[{key:'name',label:'新名称',required:true,value:cur.split('/').pop()}],
    onSubmit:v=>{hideForm();api('rename',{params:{path:cur,name:v.name}}).then(load);}});
}
function moveBox(){
  if(!SEL.size)return toast('请先勾选要移动的文件');
  const paths=[...SEL];
  pickFolder({title:'移动 '+paths.length+' 项到…',icon:'fa-truck-ramp-box',
    hint:'点文件夹进入下一级，确定好位置后点「选这里」。',
    onPick:dest=>api('move',{params:{paths,dest}}).then(load)});
}
function copyToBox(){
  if(!SEL.size)return toast('请先勾选要复制的文件');
  const paths=[...SEL];
  pickFolder({title:'复制 '+paths.length+' 项到…',icon:'fa-copy',
    hint:'点文件夹进入下一级，确定好位置后点「选这里」。',
    onPick:dest=>api('copy',{params:{paths,dest}}).then(load)});
}
function delSel(){
  if(!SEL.size)return toast('请勾选要删除的文件');
  if(!confirm('确认删除选中的 '+SEL.size+' 项？'))return;
  api('delete',{params:{paths:[...SEL]}}).then(j=>{
    if(j.ok&&j.deleted!=null) toast('已删除 '+j.deleted+' 项');
    load();
  });
}
function shareBox(){
  if(SEL.size!==1)return toast('请先勾选一个文件/文件夹');
  const cur=[...SEL][0];
  formModal({title:'创建分享链接',icon:'fa-share-nodes',submitText:'生成链接',
    hint:'有效期填 0 表示永久有效；访问密码留空表示不加密。',
    fields:[
      {key:'days',label:'有效期（天）',type:'number',value:'7'},
      {key:'pw',label:'访问密码（可选）',placeholder:'留空 = 不需要密码'}
    ],
    onSubmit:v=>{hideForm();api('share_create',{params:{path:cur,expire_days:v.days,password:v.pw}})
      .then(j=>{if(j.ok)showShare(j.url);});}});
}
function showShare(url){
  $('#genPanel').innerHTML=`<h2 class="m-0 mb-3.5 text-[17px] font-bold flex items-center gap-2">
      <i class="fa-solid fa-circle-check text-green-500"></i>分享链接已生成</h2>
    <div class="flex items-center gap-2 bg-slate-50 border border-slate-200 rounded-xl px-3.5 py-3">
      <i class="fa-solid fa-link text-brand-500 shrink-0"></i>
      <input id="cp" readonly value="${esc(url)}" class="flex-1 min-w-0 bg-transparent border-0 outline-none text-[13px] text-slate-600">
    </div>
    <div class="text-[12px] text-slate-400 mt-2.5">把链接发给对方即可访问，有效期与密码按刚才的设置生效。</div>
    <div class="flex gap-2.5 mt-4">
      <button class="${BTN} flex-1 justify-center py-3 sm:py-2.5" onclick="hideGen()">关闭</button>
      <button class="${BTN} flex-1 justify-center py-3 sm:py-2.5" onclick="window.open(document.getElementById('cp').value,'_blank')">打开</button>
      <button class="${BTN_P} flex-1 justify-center py-3 sm:py-2.5" onclick="copyText()"><i class="fa-solid fa-copy"></i>复制</button>
    </div>`;
  show($('#genMask'));$('#genMask').style.display='flex';
}
function copyText(){
  const el=$('#cp');if(!el)return;
  const t=(el.value!==undefined&&el.value!==null)?el.value:el.textContent;
  copyStr(t).then(()=>toast('已复制'),()=>{ if(el.focus)el.focus(); if(el.select)el.select(); toast('请长按选中后复制'); });
}
/** 复制到剪贴板：非 HTTPS 环境下 navigator.clipboard 不可用，回退到 execCommand */
function copyStr(t){
  if(navigator.clipboard&&window.isSecureContext)return navigator.clipboard.writeText(t);
  return new Promise((res,rej)=>{
    try{
      const ta=document.createElement('textarea');
      ta.value=t;ta.setAttribute('readonly','');
      ta.style.cssText='position:fixed;top:0;left:0;width:1px;height:1px;opacity:0';
      document.body.appendChild(ta);ta.select();ta.setSelectionRange(0,t.length);
      const ok=document.execCommand('copy');ta.remove();
      ok?res():rej(new Error('execCommand failed'));
    }catch(e){rej(e);}
  });
}
function hideGen(){hide($('#genMask'));$('#genMask').style.display='';}

/* ---------- 我的分享（管理已创建的分享链接） ---------- */
let MS_SEL=new Set(), MS_ITEMS=[];
function myShares(){
  MS_SEL=new Set(); MS_ITEMS=[];
  $('#genPanel').innerHTML=`<h2 class="m-0 mb-3.5 text-[17px] font-bold flex items-center gap-2">
      <i class="fa-solid fa-share-nodes text-brand-500"></i>我的分享</h2>
    <div class="flex items-center gap-2 mb-3">
      <label class="flex items-center gap-2 text-[13px] text-slate-600 cursor-pointer select-none">
        <input type="checkbox" id="msAll" class="w-4 h-4 accent-brand-500">全选</label>
      <span class="text-[12.5px] text-slate-400" id="msCount"></span>
      <span class="flex-1"></span>
      <button class="${BTN_D}" id="msDelSel"><i class="fa-solid fa-trash"></i>删除选中</button>
    </div>
    <div id="msBody" class="text-slate-400 text-sm">加载中…</div>
    <div class="flex gap-2.5 mt-4">
      <button class="${BTN} flex-1 justify-center py-3 sm:py-2.5" onclick="myShares()"><i class="fa-solid fa-rotate"></i>刷新</button>
      <button class="${BTN} flex-1 justify-center py-3 sm:py-2.5" onclick="hideGen()">关闭</button>
    </div>`;
  show($('#genMask'));$('#genMask').style.display='flex';
  const all=$('#msAll');
  if(all) all.onchange=()=>{
    MS_SEL = all.checked ? new Set(MS_ITEMS.map(s=>String(s.id))) : new Set();
    document.querySelectorAll('#msBody .ms-pick').forEach(cb=>cb.checked=all.checked);
    msSyncBar();
  };
  loadMyShares();
}
async function loadMyShares(){
  const j=await apig('share_my');
  const el=$('#msBody');if(!el)return;
  MS_ITEMS=j.ok?(j.items||[]):[];
  // 去掉已经不存在的选项，避免「删了但计数还留着」
  MS_SEL=new Set([...MS_SEL].filter(id=>MS_ITEMS.some(s=>String(s.id)===id)));
  if(!MS_ITEMS.length){
    el.className='py-10 text-center text-slate-400 text-sm';
    el.innerHTML='<i class="fa-regular fa-folder-open text-2xl block mb-2 opacity-50"></i>还没有创建过分享';
    msSyncBar();return;
  }
  const now=Date.now()/1000;
  el.className='space-y-2.5 max-h-[48vh] overflow-y-auto thin';
  el.innerHTML=MS_ITEMS.map(s=>{
    const url=SHARE_BASE+encodeURIComponent(s.token);
    const segs=String(s.path||'').split('/').filter(Boolean);
    const name=segs.length?segs[segs.length-1]:'（根目录）';
    const ts=s.expire?new Date(String(s.expire).replace(/-/g,'/')).getTime()/1000:0;
    const expired=ts&&ts<now;
    const meta=[s.is_dir?'文件夹':'文件',
      (s.password?'<i class="fa-solid fa-lock"></i> 有密码':'无密码'),
      (s.expire?('至 '+String(s.expire).slice(0,16)):'永久有效')].join(' · ');
    return `<div class="border border-slate-200 rounded-xl p-3 ${expired?'opacity-60':''}">
      <div class="flex items-start gap-2.5">
        <input type="checkbox" class="ms-pick w-4 h-4 accent-brand-500 mt-1 shrink-0" data-id="${s.id}"
               ${MS_SEL.has(String(s.id))?'checked':''}>
        <div class="flex-1 min-w-0">
          <div class="flex items-center gap-2 mb-1">
            <i class="fa-solid ${s.is_dir?'fa-folder text-amber-400':'fa-file text-slate-400'}"></i>
            <span class="flex-1 text-sm font-semibold break-all">${esc(name)}</span>
            ${expired?'<span class="text-[11px] px-2 py-0.5 rounded-md bg-slate-100 text-slate-500 shrink-0">已过期</span>':''}
          </div>
          <div class="text-[12px] text-slate-400 mb-2.5">${meta}</div>
          <div class="flex gap-2">
            <button class="${BTN} flex-1 justify-center py-2" data-copy="${esc(url)}"><i class="fa-solid fa-copy"></i>复制</button>
            <button class="${BTN} flex-1 justify-center py-2" data-open="${esc(url)}"><i class="fa-solid fa-arrow-up-right-from-square"></i>打开</button>
            <button class="${BTN_D} justify-center py-2" data-del="${s.id}"><i class="fa-solid fa-trash"></i></button>
          </div>
        </div>
      </div></div>`;
  }).join('');
  el.querySelectorAll('.ms-pick').forEach(cb=>{
    cb.onchange=()=>{ cb.checked?MS_SEL.add(String(cb.dataset.id)):MS_SEL.delete(String(cb.dataset.id)); msSyncBar(); };
  });
  el.querySelectorAll('button[data-copy]').forEach(b=>b.onclick=()=>
    copyStr(b.dataset.copy).then(()=>toast('已复制'),()=>toast('复制失败，请长按链接手动复制')));
  el.querySelectorAll('button[data-open]').forEach(b=>b.onclick=()=>window.open(b.dataset.open,'_blank'));
  el.querySelectorAll('button[data-del]').forEach(b=>b.onclick=()=>msDel([b.dataset.del]));
  msSyncBar();
}
function msSyncBar(){
  const all=$('#msAll'),cnt=$('#msCount'),btn=$('#msDelSel');
  if(!all||!btn)return;
  const n=MS_SEL.size,total=MS_ITEMS.length;
  all.checked = total>0 && n===total;
  all.indeterminate = n>0 && n<total;
  cnt.textContent = total?('已选 '+n+' / '+total):'';
  btn.disabled = (n===0);
  btn.style.opacity = n===0?'.45':'1';
  btn.style.cursor  = n===0?'not-allowed':'pointer';
  btn.onclick = ()=>{ if(MS_SEL.size) msDel([...MS_SEL]); };
}
/** 删除分享（单条传 [id]，批量传全部选中） */
async function msDel(ids){
  if(!ids||!ids.length)return;
  if(!confirm(ids.length>1?('删除选中的 '+ids.length+' 条分享？删除后链接立即失效。')
                          :'删除这条分享？删除后链接立即失效。'))return;
  const j=await api('share_del',{params:{ids}});
  if(j.ok)toast('已删除 '+j.deleted+' 条');
  MS_SEL=new Set();
  loadMyShares();
}
function redeemBox(){
  formModal({title:'兑换会员',icon:'fa-ticket',submitText:'立即兑换',
    hint:'卡密会在当前到期时间之后累加会员时长。',
    fields:[{key:'code',label:'卡密',required:true,placeholder:'请输入卡密'}],
    onSubmit:v=>{hideForm();api('card_redeem',{params:{code:v.code}})
      .then(j=>{if(j.ok){USER=j.user;renderUser();toast('兑换成功：'+j.pkg+' 至 '+j.until);}});}});
}
async function doSearch(q){if(!q)return;const j=await apig('search',{q});if(j.ok)renderSearch(j.items,q);}
function renderSearch(items,q){
  const app=$('#app');
  app.innerHTML=`<div class="flex items-center gap-2 mb-3.5">
      <button class="${BTN}" onclick="load()"><i class="fa-solid fa-arrow-left"></i>返回</button>
      <span class="text-[13px] text-slate-500">“${esc(q)}” 共 ${items.length} 条</span></div>`;
  const grid=document.createElement('div');
  grid.className='bg-white border border-slate-200 rounded-2xl overflow-hidden shadow-[0_14px_40px_-30px_rgba(20,40,90,.6)]';
  items.forEach(it=>{
    const r=document.createElement('div');
    r.className='flex items-center gap-3 px-4 py-2.5 border-b border-slate-100 last:border-b-0 text-sm hover:bg-slate-50 transition';
    r.innerHTML=`<div class="flex items-center justify-center rounded-[10px] bg-gradient-to-br from-slate-50 to-brand-50 shrink-0" style="width:34px;height:34px">${fileIcon(it.name,it.isDir)}</div>
      <div class="flex-1 min-w-0 cursor-pointer break-all"></div>
      <div class="text-slate-400 text-xs w-[110px] text-right shrink-0">${it.isDir?'':fmtSize(it.size)}</div>`;
    const nm=r.querySelector('div:nth-child(2)');
    nm.textContent=(it.path||it.name);
    nm.onclick=()=>{ if(it.isDir){CUR=it.path||it.name;load();} else downloadItem(it); };
    grid.appendChild(r);
  });
  app.appendChild(grid);
}
/* ---------- 表单弹层（替代浏览器原生 prompt，手机上从底部滑出） ---------- */
let FORM_OK=null;
function formModal(cfg){
  const fs=cfg.fields||[];
  $('#formPanel').innerHTML=`
    <div class="sm:hidden w-10 h-1 rounded-full bg-slate-200 mx-auto mb-4"></div>
    <h2 class="m-0 mb-4 text-[17px] font-bold flex items-center gap-2">
      <i class="fa-solid ${cfg.icon||'fa-pen'} text-brand-500"></i>${esc(cfg.title)}</h2>
    ${fs.map((x,i)=>`
      <label class="block text-xs font-semibold text-slate-500 mb-1.5 ${i?'mt-3.5':''}">${esc(x.label)}</label>
      <input id="fm_${x.key}" type="${x.type||'text'}" value="${esc(x.value==null?'':x.value)}"
             placeholder="${esc(x.placeholder||'')}" ${x.type==='number'?'inputmode="numeric"':''}
             class="w-full px-3 py-3 sm:py-2.5 rounded-xl border border-slate-200 bg-slate-50 text-[15px] sm:text-sm outline-none
                    focus:border-brand-500 focus:bg-white focus:ring-4 focus:ring-brand-500/15 transition">`).join('')}
    ${cfg.hint?`<div class="text-[12px] text-slate-400 mt-2.5 leading-relaxed">${cfg.hint}</div>`:''}
    <div class="text-red-500 text-[13px] mt-2.5 min-h-[18px]" id="fmErr"></div>
    <div class="flex gap-2.5 mt-2">
      <button class="${BTN} flex-1 justify-center py-3 sm:py-2.5" onclick="hideForm()">取消</button>
      <button class="${BTN_P} flex-1 justify-center py-3 sm:py-2.5" id="fmOk">
        <i class="fa-solid ${cfg.submitIcon||'fa-check'}"></i>${esc(cfg.submitText||'确定')}</button>
    </div>`;
  show($('#formMask'));
  FORM_OK=function(){
    const v={};
    for(const x of fs){
      const el=$('#fm_'+x.key);
      v[x.key]=el?el.value.trim():'';
      if(x.required&&!v[x.key]){$('#fmErr').textContent='请填写「'+x.label+'」';if(el)el.focus();return;}
    }
    cfg.onSubmit(v);
  };
  $('#fmOk').onclick=()=>{if(FORM_OK)FORM_OK();};
  $('#formPanel').querySelectorAll('input').forEach(el=>{
    el.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();if(FORM_OK)FORM_OK();}});
  });
  const first=fs[0]?$('#fm_'+fs[0].key):null;
  if(first&&window.matchMedia('(min-width:640px)').matches){first.focus();if(first.select)first.select();}
}
function hideForm(){hide($('#formMask'));FORM_OK=null;}

/* ---------- 文件夹选择器（移动/复制用，不用手打路径） ---------- */
let PICK_CFG=null,PICK_CUR='';
function pickFolder(cfg){PICK_CFG=cfg;PICK_CUR=CUR;renderPick();}
async function renderPick(){
  const cfg=PICK_CFG;if(!cfg)return;
  const j=await apig('list',{path:PICK_CUR});
  const dirs=(j.ok?(j.items||[]):[]).filter(x=>x.isDir);
  const up=PICK_CUR?PICK_CUR.split('/').slice(0,-1).join('/'):null;
  const rows=dirs.length
    ?dirs.map(d=>`<button data-d="${esc(d.name)}" class="w-full flex items-center gap-3 px-4 py-3 border-0 bg-white border-b border-slate-100 last:border-b-0 text-left cursor-pointer hover:bg-slate-50 transition">
        <i class="fa-solid fa-folder text-amber-400"></i>
        <span class="flex-1 text-sm break-all">${esc(d.name)}</span>
        <i class="fa-solid fa-chevron-right text-slate-300 text-xs"></i></button>`).join('')
    :'<div class="py-10 text-center text-slate-400 text-sm"><i class="fa-regular fa-folder-open text-2xl block mb-2 opacity-50"></i>没有子文件夹</div>';
  $('#formPanel').innerHTML=`
    <div class="sm:hidden w-10 h-1 rounded-full bg-slate-200 mx-auto mb-4"></div>
    <h2 class="m-0 mb-2 text-[17px] font-bold flex items-center gap-2">
      <i class="fa-solid ${cfg.icon||'fa-folder-tree'} text-brand-500"></i>${esc(cfg.title)}</h2>
    <div class="text-[12.5px] text-slate-500 mb-2.5 break-all">
      目标位置：<b class="text-slate-700">/${esc(PICK_CUR)}</b></div>
    <div class="border border-slate-200 rounded-xl overflow-hidden max-h-[46vh] overflow-y-auto thin">
      ${up!==null?`<button data-up="1" class="w-full flex items-center gap-3 px-4 py-3 border-0 bg-slate-50 border-b border-slate-100 text-left cursor-pointer hover:bg-slate-100 transition">
        <i class="fa-solid fa-arrow-turn-up text-slate-400"></i><span class="text-sm">返回上一级</span></button>`:''}
      ${rows}
    </div>
    ${cfg.hint?`<div class="text-[12px] text-slate-400 mt-2.5">${esc(cfg.hint)}</div>`:''}
    <div class="flex gap-2.5 mt-3">
      <button class="${BTN} flex-1 justify-center py-3 sm:py-2.5" onclick="hideForm()">取消</button>
      <button class="${BTN_P} flex-1 justify-center py-3 sm:py-2.5" id="pkOk">
        <i class="fa-solid fa-check"></i>选这里</button>
    </div>`;
  show($('#formMask'));
  $('#formPanel').querySelectorAll('button[data-d]').forEach(b=>{
    b.onclick=()=>{PICK_CUR=(PICK_CUR?PICK_CUR+'/':'')+b.dataset.d;renderPick();};
  });
  const ub=$('#formPanel').querySelector('button[data-up]');
  if(ub)ub.onclick=()=>{PICK_CUR=up;renderPick();};
  $('#pkOk').onclick=()=>{const cb=PICK_CFG.onPick;hideForm();cb(PICK_CUR);};
}

/* ---------- 启动 ---------- */
// 入场动画结束后把类摘掉：避免动画残留状态影响 position:fixed 的底栏定位
document.addEventListener('animationend', e => {
  if (e.target && e.target.id === 'appView' && e.animationName === 'viewIn') e.target.classList.remove('view-in');
});
if(!REGISTER_OPEN)hide($('#tabReg'));
switchAuth('login');
if(ME_INIT){
  // 已登录：服务端已把网盘界面渲染出来了，直接加载文件列表即可（无闪烁、无多余请求）
  USER=ME_INIT;renderUser();load();
}else{
  // 未登录：服务端本来就渲染的是登录页，只需补个底部说明
  footNote();
}
</script>
</body>
</html>
