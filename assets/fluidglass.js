/*!
 * fluidglass.js — 从 fluidglass-main(Vue + ogl + WebGL2) 提取的「免构建」独立版本。
 * 保留原始管线：流场 → 速度场 → 压力场 → 反应扩散 → 玻璃折射着色。
 * 不依赖 Vue / ogl / 打包工具，任意页面 <script src> 引入即可。
 * 用法：FluidGlass.init(containerElement, { maskText:'我的网盘', palette:{...} })
 * 若浏览器不支持 WebGL2 浮点渲染，init 会返回 null，调用方可回退到 CSS 背景。
 */
(function (global) {
  'use strict';

  // ---------------- GLSL 源码 ----------------
  var VERT = [
    'attribute vec2 uv;',
    'attribute vec2 position;',
    'varying vec2 vUv;',
    'void main(){ vUv = uv; gl_Position = vec4(position, 0.0, 1.0); }'
  ].join('\n');

  var UTIL = [
    '#define PI 3.14159265358979',
    'vec2 packFloat(float v){ return vec2(v); }',
    'float unpackFloat(vec2 v){ return v.x; }',
    'vec4 packField(vec2 v){ return v.rgrg; }',
    'vec2 unpackField(vec4 v){ return v.rg; }'
  ].join('\n');

  var FRAG = {};

  // 鼠标流场（替代 ogl.Flowmap，用 ping-pong 目标累积并衰减）
  FRAG.flow = [
    'precision highp float;',
    'varying vec2 vUv;',
    'uniform sampler2D prevMap;',
    'uniform vec2 uMouse;',
    'uniform vec2 uVelocity;',
    'uniform float uDissipation;',
    'uniform float uFalloff;',
    'uniform float uAspect;',
    'uniform float uAlpha;',
    'void main(){',
    '  vec4 prev = texture2D(prevMap, vUv) * uDissipation;',
    '  vec2 cursor = vUv - uMouse;',
    '  cursor.x *= uAspect;',
    '  float dist = length(cursor);',
    '  float brush = exp(-(dist * dist) / (2.0 * uFalloff * uFalloff));',
    '  vec2 add = uVelocity * uAlpha * brush;',
    '  gl_FragColor = vec4(prev.rg + add, 0.0, 1.0);',
    '}'
  ].join('\n');

  FRAG.advection = [
    'precision highp float;',
    'varying vec2 vUv;',
    'uniform sampler2D inputMap;',
    'uniform sampler2D velocityMap;',
    'uniform vec2 uSize;',
    UTIL,
    'void main(){',
    '  vec2 delta = 1.0 / uSize;',
    '  vec2 velocity = unpackField(texture2D(velocityMap, vUv));',
    '  vec2 displacement = -velocity;',
    '  float factor = 0.9;',
    '  vec4 displaced = texture2D(inputMap, vUv + displacement * delta * 0.1);',
    '  gl_FragColor = texture2D(inputMap, vUv) * (1.0 - factor) + displaced * factor;',
    '}'
  ].join('\n');

  FRAG.velocityToPressure = [
    'precision highp float;',
    'varying vec2 vUv;',
    'uniform sampler2D velocityMap;',
    'uniform vec2 uSize;',
    UTIL,
    'void main(){',
    '  vec2 delta = 4.0 / uSize;',
    '  vec2 center = unpackField(texture2D(velocityMap, vUv));',
    '  vec2 left = unpackField(texture2D(velocityMap, vUv + delta * vec2(-1.0, 0.0)));',
    '  vec2 right = unpackField(texture2D(velocityMap, vUv + delta * vec2(1.0, 0.0)));',
    '  vec2 bottom = unpackField(texture2D(velocityMap, vUv + delta * vec2(0.0, -1.0)));',
    '  vec2 top = unpackField(texture2D(velocityMap, vUv + delta * vec2(0.0, 1.0)));',
    '  float divergent = (right.x - left.x) + (top.y - bottom.y);',
    '  gl_FragColor.rg = packFloat(divergent / 4.0 * 0.5 + 0.5);',
    '}'
  ].join('\n');

  FRAG.velocityCorrection = [
    'precision highp float;',
    'varying vec2 vUv;',
    'uniform sampler2D pressureMap;',
    'uniform sampler2D velocityMap;',
    'uniform vec2 uSize;',
    UTIL,
    'void main(){',
    '  vec2 delta = 4.0 / uSize;',
    '  float center = unpackFloat(texture2D(pressureMap, vUv).rg);',
    '  float left = unpackFloat(texture2D(pressureMap, vUv + delta * vec2(-1.0, 0.0)).rg);',
    '  float right = unpackFloat(texture2D(pressureMap, vUv + delta * vec2(1.0, 0.0)).rg);',
    '  float bottom = unpackFloat(texture2D(pressureMap, vUv + delta * vec2(0.0, -1.0)).rg);',
    '  float top = unpackFloat(texture2D(pressureMap, vUv + delta * vec2(0.0, 1.0)).rg);',
    '  vec2 gradient = vec2(right - left, top - bottom);',
    '  vec2 velocity = unpackField(texture2D(velocityMap, vUv)) + gradient * 2.0;',
    '  gl_FragColor = packField(velocity);',
    '}'
  ].join('\n');

  FRAG.fluidVelocity = [
    'precision highp float;',
    'varying vec2 vUv;',
    'uniform sampler2D pressureMap;',
    'uniform sampler2D velocityMap;',
    'uniform sampler2D flowMap;',
    'uniform vec2 uSize;',
    UTIL,
    'void main(){',
    '  vec2 delta = 2.0 / uSize;',
    '  vec2 velocity = unpackField(texture2D(velocityMap, vUv));',
    '  vec2 velocity_left = unpackField(texture2D(velocityMap, vUv + delta * vec2(-1.0, 0.0)));',
    '  vec2 velocity_right = unpackField(texture2D(velocityMap, vUv + delta * vec2(1.0, 0.0)));',
    '  vec2 velocity_bottom = unpackField(texture2D(velocityMap, vUv + delta * vec2(0.0, -1.0)));',
    '  vec2 velocity_top = unpackField(texture2D(velocityMap, vUv + delta * vec2(0.0, 1.0)));',
    '  vec2 flow = unpackField(texture2D(flowMap, vUv));',
    '  float center = texture2D(pressureMap, vUv).a;',
    '  float right = texture2D(pressureMap, vUv + delta * vec2(1.0, 0.0)).a;',
    '  float left = texture2D(pressureMap, vUv + delta * vec2(-1.0, 0.0)).a;',
    '  float top = texture2D(pressureMap, vUv + delta * vec2(0.0, 1.0)).a;',
    '  float bottom = texture2D(pressureMap, vUv + delta * vec2(0.0, -1.0)).a;',
    '  vec2 gradient = vec2(right - left, top - bottom);',
    '  vec2 diffusion = (velocity_left + velocity_right + velocity_bottom + velocity_top) / 4.0 - velocity;',
    '  vec2 acceleration = -gradient * 0.01;',
    '  velocity = velocity * 0.9995 + acceleration / (center + 0.001) + diffusion + flow * 0.1;',
    '  float magnitude = length(velocity);',
    '  velocity = velocity / max(1e-5, magnitude) * min(10.0, magnitude);',
    '  gl_FragColor = packField(velocity);',
    '}'
  ].join('\n');

  FRAG.reactionDiffusion = [
    'precision highp float;',
    'varying vec2 vUv;',
    'uniform sampler2D pressureMap;',
    'uniform sampler2D maskTexture;',
    'uniform float feed0;',
    'uniform float kill0;',
    'uniform vec2 uSize;',
    UTIL,
    'void main(){',
    '  vec2 delta = 1.0 / uSize;',
    '  vec4 center = texture2D(pressureMap, vUv);',
    '  vec4 maskInput = texture2D(maskTexture, vUv);',
    '  vec4 left = texture2D(pressureMap, vUv + delta * vec2(-1.0, 0.0));',
    '  vec4 right = texture2D(pressureMap, vUv + delta * vec2(1.0, 0.0));',
    '  vec4 bottom = texture2D(pressureMap, vUv + delta * vec2(0.0, -1.0));',
    '  vec4 top = texture2D(pressureMap, vUv + delta * vec2(0.0, 1.0));',
    '  vec4 corner1 = texture2D(pressureMap, vUv + delta * vec2(-1.0, 1.0));',
    '  vec4 corner2 = texture2D(pressureMap, vUv + delta * vec2(1.0, 1.0));',
    '  vec4 corner3 = texture2D(pressureMap, vUv + delta * vec2(-1.0, -1.0));',
    '  vec4 corner4 = texture2D(pressureMap, vUv + delta * vec2(1.0, -1.0));',
    '  vec4 laplacian = (left + right + bottom + top) * 0.2 + (corner1 + corner2 + corner3 + corner4) * 0.05 - center;',
    '  float feed = feed0 + (vUv.x - 0.5) * 0.02;',
    '  float kill_compensated = kill0 - 7.0 * ((feed - 0.065) * (feed - 0.065) - (feed0 - 0.065) * (feed0 - 0.065));',
    '  float r = length((vUv - 0.5) * uSize) / min(uSize.x, uSize.y);',
    '  float kill = kill_compensated + abs(vUv.y - 0.5) * 0.04;',
    '  float mask = maskInput.r * 0.1;',
    '  vec3 diffusion = vec3(0.4, 0.1, 0.1) * 8.0;',
    '  vec3 reaction = vec3(-1.0, 1.0, 1.0);',
    '  vec3 balance = vec3(1.0, mask, mask);',
    '  vec3 damping = vec3(feed, feed + kill, feed + kill);',
    '  vec3 density = vec3(1.0, 0.0, 0.0);',
    '  vec3 change = diffusion * laplacian.xyz + reaction * center.x * center.y * center.z + (balance - center.xyz) * damping;',
    '  vec3 result = center.xyz + change * 0.3;',
    '  gl_FragColor.xyz = result.xyz;',
    '  gl_FragColor.a = 1.0 - dot(density, result);',
    '}'
  ].join('\n');

  FRAG.initializePressure = [
    'precision highp float;',
    'varying vec2 vUv;',
    UTIL,
    'void main(){',
    '  gl_FragColor.rgb = vec3(0.0);',
    '  gl_FragColor.a = 0.0;',
    '}'
  ].join('\n');

  FRAG.displayTexture = [
    'precision highp float;',
    'uniform sampler2D textureMap;',
    'uniform bool showAlpha;',
    'varying vec2 vUv;',
    UTIL,
    'void main(){',
    '  gl_FragColor = texture2D(textureMap, vUv);',
    '  if(showAlpha){ gl_FragColor.rgb = gl_FragColor.aaa; }',
    '}'
  ].join('\n');

  // 背景：三个随时间游走的圆 + 视差位移
  FRAG.backgroundClock = [
    'precision highp float;',
    'varying vec2 vUv;',
    'uniform vec2 uSize;',
    'uniform vec3 clockHands;',
    'uniform vec3 bgcolor;',
    'uniform vec3 circlecolor1;',
    'uniform vec3 circlecolor2;',
    'uniform vec3 circlecolor3;',
    'uniform vec2 parallax;',
    UTIL,
    'vec3 drawCircle(vec2 coord, float t){',
    '  float radius = max(uSize.x, uSize.y) * 0.5;',
    '  vec2 origin = vec2(sin(t * PI * 2.0), cos(t * PI * 2.0)) * radius;',
    '  coord -= origin;',
    '  float r = length(coord) / radius;',
    '  float f = 1.0 / (abs(r - 1.0) * 100.0 + 1.0);',
    '  vec2 displacement = -coord / (sqrt(max(0.0, 1.0 - r * r)) + 0.01) * f * step(r, 1.0);',
    '  f = 1.0 / (abs(r - 1.0) * 200.0 + 1.0);',
    '  f = f + step(r, 1.0) * 0.05 * (r + 1.0);',
    '  return vec3(displacement, f);',
    '}',
    'void main(){',
    '  vec3 final_color = vec3(0.0);',
    '  for(int i = 0; i < 1; i++){',
    '    for(int j = 0; j < 1; j++){',
    '      vec2 coord = (vUv - 0.5) * uSize + vec2(float(i), float(j)) / 2.0 + parallax * 2.0;',
    '      float radius = length(coord) / min(uSize.x, uSize.y);',
    '      float clock = atan(coord.y, coord.x);',
    '      float tick = fract(0.25 - clock / PI / 2.0);',
    '      vec3 circle3 = drawCircle(coord, clockHands.z / 60.0);',
    '      coord += circle3.xy * 0.1 + parallax * 10.0;',
    '      vec3 circle2 = drawCircle(coord, clockHands.y / 60.0);',
    '      coord += circle2.xy * 0.1 + parallax * 20.0;',
    '      vec3 circle1 = drawCircle(coord, clockHands.x / 12.0);',
    '      vec3 color = bgcolor;',
    '      color = mix(color, circlecolor1, circle1.z);',
    '      color = mix(color, circlecolor2, circle2.z);',
    '      color = mix(color, circlecolor3, circle3.z);',
    '      final_color = final_color + color;',
    '    }',
    '  }',
    '  gl_FragColor.rgb = final_color;',
    '  gl_FragColor.a = 1.0;',
    '}'
  ].join('\n');

  // 最终玻璃折射着色
  FRAG.glassShading = [
    'precision highp float;',
    'varying vec2 vUv;',
    'uniform sampler2D pressureMap;',
    'uniform sampler2D backgroundMap;',
    'uniform vec3 glassColor;',
    'uniform float shadowFactor;',
    'uniform float brightFactor;',
    'uniform vec2 parallax;',
    'uniform vec2 uSize;',
    UTIL,
    'vec3 my_reflection(vec3 normal, vec3 incoming){',
    '  float cos_value = dot(incoming, normal);',
    '  vec3 cos_vec = cos_value * normal;',
    '  vec3 reflected = incoming - cos_vec * 2.0;',
    '  return reflected / length(reflected);',
    '}',
    'vec3 my_refraction(vec3 normal, vec3 incoming, float n2){',
    '  float cos_value = dot(incoming, normal);',
    '  vec3 cos_vec = cos_value * normal;',
    '  vec3 sin_vec = incoming - cos_vec;',
    '  float sin_value = length(sin_vec);',
    '  float cos_value22 = n2 * n2 - sin_value * sin_value;',
    '  if(cos_value22 < 0.0) return my_reflection(normal, incoming);',
    '  float cos_value2 = sqrt(cos_value22);',
    '  vec3 refracted = cos_value2 * normal + sin_vec;',
    '  return refracted / length(refracted);',
    '}',
    'float thickness(vec4 p){',
    '  float t = smoothstep(0.45, 0.95, p.a);',
    '  return sqrt(t);',
    '}',
    'void main(){',
    '  vec2 delta = 1.0 / uSize;',
    '  vec4 final_color = vec4(0.0);',
    '  for(int si = 0; si < 2; si++){',
    '    for(int sj = 0; sj < 2; sj++){',
    '      vec2 uv = vUv + delta * vec2(float(si), float(sj)) * 0.5;',
    '      vec4 center = texture2D(pressureMap, uv);',
    '      vec4 left = texture2D(pressureMap, uv + delta * vec2(-1.0, 0.0));',
    '      vec4 right = texture2D(pressureMap, uv + delta * vec2(1.0, 0.0));',
    '      vec4 bottom = texture2D(pressureMap, uv + delta * vec2(0.0, -1.0));',
    '      vec4 top = texture2D(pressureMap, uv + delta * vec2(0.0, 1.0));',
    '      vec2 gradient = vec2(thickness(right) - thickness(left), thickness(top) - thickness(bottom)) * 0.7;',
    '      vec3 normal = vec3(-gradient.x, -gradient.y, 1.0);',
    '      normal = normal / length(normal);',
    '      vec3 incoming = vec3(parallax, 1.0);',
    '      incoming = incoming / length(incoming);',
    '      float n2 = 1.33;',
    '      vec3 refracted = my_refraction(normal, incoming, n2);',
    '      refracted = my_refraction(normal * vec3(-1.0, -1.0, 1.0), refracted, 1.0 / n2);',
    '      vec2 displacement = refracted.xy / refracted.z - parallax;',
    '      float r_r = texture2D(backgroundMap, uv + displacement * 1.0).r;',
    '      float r_g = texture2D(backgroundMap, uv + displacement * 1.05).g;',
    '      float r_b = texture2D(backgroundMap, uv + displacement * 1.1).b;',
    '      vec4 background_T = vec4(r_r, r_g, r_b, 1.0);',
    '      vec3 incoming_clamped = incoming;',
    '      incoming_clamped.z = clamp(incoming_clamped.z, 0.8, 1.0);',
    '      incoming_clamped.xy /= max(length(incoming_clamped.xy), 0.0001);',
    '      incoming_clamped.xy *= sqrt(1.0 - incoming_clamped.z);',
    '      vec3 reflected_clamped = my_reflection(normal, incoming_clamped);',
    '      float light = abs(dot(reflected_clamped, vec3(-0.1, 0.6, 0.01)));',
    '      light = step(0.1, light) * light * 8.0;',
    '      vec4 background_R = vec4(vec3(light), 0.0) * vec4(glassColor, 1.0);',
    '      float R = pow(1.0 - normal.z, 0.5) * smoothstep(0.0, 0.01, thickness(center));',
    '      float t = thickness(center);',
    '      vec4 color = background_R * R + background_T * (1.0 - R) * (1.0 - shadowFactor * t) + (t * brightFactor);',
    '      color.rgb = color.rgb * mix(vec3(1.0), glassColor, t);',
    '      final_color = final_color + color * 0.25;',
    '    }',
    '  }',
    '  gl_FragColor = final_color;',
    '}'
  ].join('\n');

  // ---------------- 默认外观 ----------------
  var DEFAULT_PALETTE = {
    bgcolor: [0.043, 0.055, 0.11],      // 深墨蓝
    circlecolor1: [0.18, 0.42, 0.98],   // 蓝
    circlecolor2: [0.45, 0.26, 0.95],   // 紫
    circlecolor3: [0.09, 0.72, 0.72]    // 青
  };

  // ---------------- 运行时 ----------------
  function compile(gl, type, src) {
    var sh = gl.createShader(type);
    gl.shaderSource(sh, src);
    gl.compileShader(sh);
    if (!gl.getShaderParameter(sh, gl.COMPILE_STATUS)) {
      var log = gl.getShaderInfoLog(sh);
      gl.deleteShader(sh);
      throw new Error('Shader compile failed: ' + log);
    }
    return sh;
  }

  function Program(gl, frag) {
    var p = gl.createProgram();
    var vs = compile(gl, gl.VERTEX_SHADER, VERT);
    var fs = compile(gl, gl.FRAGMENT_SHADER, frag);
    gl.attachShader(p, vs);
    gl.attachShader(p, fs);
    gl.bindAttribLocation(p, 0, 'position');
    gl.bindAttribLocation(p, 1, 'uv');
    gl.linkProgram(p);
    gl.deleteShader(vs);
    gl.deleteShader(fs);
    if (!gl.getProgramParameter(p, gl.LINK_STATUS)) {
      throw new Error('Program link failed: ' + gl.getProgramInfoLog(p));
    }
    this.program = p;
    this.u = {};
    var n = gl.getProgramParameter(p, gl.ACTIVE_UNIFORMS);
    for (var i = 0; i < n; i++) {
      var info = gl.getActiveUniform(p, i);
      if (!info) continue;
      var name = info.name.replace(/\[0\]$/, '');
      this.u[name] = { loc: gl.getUniformLocation(p, info.name), type: info.type };
    }
  }

  function RenderTarget(gl, w, h) {
    this.gl = gl;
    this.width = w;
    this.height = h;
    this.tex = gl.createTexture();
    this.fb = gl.createFramebuffer();
    this.allocate(w, h);
  }
  RenderTarget.prototype.allocate = function (w, h) {
    var gl = this.gl;
    this.width = w;
    this.height = h;
    gl.bindTexture(gl.TEXTURE_2D, this.tex);
    gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA16F, w, h, 0, gl.RGBA, gl.HALF_FLOAT, null);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.LINEAR);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);
    gl.bindFramebuffer(gl.FRAMEBUFFER, this.fb);
    gl.framebufferTexture2D(gl.FRAMEBUFFER, gl.COLOR_ATTACHMENT0, gl.TEXTURE_2D, this.tex, 0);
    gl.bindFramebuffer(gl.FRAMEBUFFER, null);
  };

  function init(container, options) {
    options = options || {};
    var palette = {};
    for (var k in DEFAULT_PALETTE) {
      palette[k] = (options.palette && options.palette[k]) ? options.palette[k] : DEFAULT_PALETTE[k];
    }
    var glassColor = options.glassColor || [1.0, 1.0, 1.0];
    var shadowFactor = (options.shadowFactor != null) ? options.shadowFactor : 0.05;
    var brightFactor = (options.brightFactor != null) ? options.brightFactor : 0.05;
    var maskText = (options.maskText != null) ? options.maskText : '';
    var isMobile = /Android|iPhone|iPad|iPod|Windows Phone|Mobile/i.test(navigator.userAgent || '');
    var iterations = (options.iterations != null) ? options.iterations : 10;
    var maxDpr = options.maxDpr || (isMobile ? 1.25 : 1.5);
    // 仿真总像素预算。
    // 原版 fluidglass 是把仿真跑到接近画布尺寸的（很清晰）；之前这里写死 maxSide=512，
    // 相当于把图案放大约 4 倍 → 又糊又"大"。现在改为跟随画布尺寸，只用总像素兜底性能。
    var simBudget = options.simBudget || (isMobile ? 380000 : 1200000);
    // 鼠标流场的注入强度：原版 ogl.Flowmap 实际会把速度再乘一次 falloff(0.12)，
    // 之前直接用 0.8 相当于放大了约 6 倍，会"甩"得太猛，这里收到接近原版的手感。
    var flowStrength = (options.flowStrength != null) ? options.flowStrength : 0.14;
    // 视差幅度（背景随鼠标轻微平移），太大容易"晃"
    var parallaxStrength = (options.parallaxStrength != null) ? options.parallaxStrength : 0.7;
    var parallaxMax = 0.07;

    var canvas = document.createElement('canvas');
    // 初始透明，首帧渲染成功后再淡入，避免与 CSS 兜底背景之间出现跳变
    canvas.style.cssText = 'position:absolute;inset:0;width:100%;height:100%;display:block;opacity:0;transition:opacity .6s ease';
    var glOpts = { alpha: false, antialias: false, depth: false, stencil: false, powerPreference: 'high-performance' };
    var gl = canvas.getContext('webgl2', glOpts);
    if (!gl) { return null; }

    var hasFloat = gl.getExtension('EXT_color_buffer_float') || gl.getExtension('EXT_color_buffer_half_float');
    gl.getExtension('OES_texture_float_linear');
    if (!hasFloat) { return null; }

    if (container) container.appendChild(canvas);

    // 上下文丢失（多显卡切换、系统休眠等）时直接回退到 CSS 背景，避免整屏变黑
    canvas.addEventListener('webglcontextlost', function (ev) {
      ev.preventDefault();
      alive = false;
      if (raf) { cancelAnimationFrame(raf); raf = 0; }
      canvas.style.display = 'none';
    }, false);

    gl.disable(gl.DEPTH_TEST);
    gl.disable(gl.BLEND);
    gl.disable(gl.CULL_FACE);

    // 全屏三角形
    var vao = gl.createVertexArray();
    gl.bindVertexArray(vao);
    var posBuf = gl.createBuffer();
    gl.bindBuffer(gl.ARRAY_BUFFER, posBuf);
    gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 3, -1, -1, 3]), gl.STATIC_DRAW);
    gl.enableVertexAttribArray(0);
    gl.vertexAttribPointer(0, 2, gl.FLOAT, false, 0, 0);
    var uvBuf = gl.createBuffer();
    gl.bindBuffer(gl.ARRAY_BUFFER, uvBuf);
    gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([0, 0, 2, 0, 0, 2]), gl.STATIC_DRAW);
    gl.enableVertexAttribArray(1);
    gl.vertexAttribPointer(1, 2, gl.FLOAT, false, 0, 0);
    gl.bindVertexArray(null);

    var prog = {
      flow: new Program(gl, FRAG.flow),
      advection: new Program(gl, FRAG.advection),
      velocityToPressure: new Program(gl, FRAG.velocityToPressure),
      velocityCorrection: new Program(gl, FRAG.velocityCorrection),
      fluidVelocity: new Program(gl, FRAG.fluidVelocity),
      reactionDiffusion: new Program(gl, FRAG.reactionDiffusion),
      initializePressure: new Program(gl, FRAG.initializePressure),
      displayTexture: new Program(gl, FRAG.displayTexture),
      backgroundClock: new Program(gl, FRAG.backgroundClock),
      glassShading: new Program(gl, FRAG.glassShading)
    };

    function setUniforms(p, values) {
      var unit = 0;
      gl.useProgram(p.program);
      for (var key in values) {
        var u = p.u[key];
        if (!u) continue;
        var v = values[key];
        if (v && typeof v === 'object' && v.tex) {
          gl.activeTexture(gl.TEXTURE0 + unit);
          gl.bindTexture(gl.TEXTURE_2D, v.tex);
          gl.uniform1i(u.loc, unit);
          unit++;
          continue;
        }
        switch (u.type) {
          case gl.FLOAT: gl.uniform1f(u.loc, v); break;
          case gl.FLOAT_VEC2: gl.uniform2fv(u.loc, v); break;
          case gl.FLOAT_VEC3: gl.uniform3fv(u.loc, v); break;
          case gl.FLOAT_VEC4: gl.uniform4fv(u.loc, v); break;
          case gl.INT:
          case gl.BOOL:
          case gl.SAMPLER_2D: gl.uniform1i(u.loc, v | 0); break;
        }
      }
    }

    function draw(target, p, values) {
      if (target) {
        gl.bindFramebuffer(gl.FRAMEBUFFER, target.fb);
        gl.viewport(0, 0, target.width, target.height);
      } else {
        gl.bindFramebuffer(gl.FRAMEBUFFER, null);
        gl.viewport(0, 0, canvas.width, canvas.height);
      }
      setUniforms(p, values);
      gl.bindVertexArray(vao);
      gl.drawArrays(gl.TRIANGLES, 0, 3);
      gl.bindVertexArray(null);
    }

    // 4 个仿真目标
    var SIM = 512;
    var pressure = new RenderTarget(gl, SIM, SIM);
    var pressureTemp = new RenderTarget(gl, SIM, SIM);
    var velocity = new RenderTarget(gl, SIM, SIM);
    var velocityTemp = new RenderTarget(gl, SIM, SIM);
    var background = new RenderTarget(gl, SIM, SIM);
    // 流场 ping-pong
    var flowA = new RenderTarget(gl, SIM, SIM);
    var flowB = new RenderTarget(gl, SIM, SIM);

    draw(pressure, prog.initializePressure, {});
    draw(flowA, prog.initializePressure, {});
    draw(flowB, prog.initializePressure, {});

    // 文字遮罩（反应扩散的种子）
    var mcanvas = document.createElement('canvas');
    mcanvas.width = SIM; mcanvas.height = SIM;
    var mctx = mcanvas.getContext('2d');
    var maskTex = gl.createTexture();
    var lastMaskKey = '';

    function drawMask() {
      var W = mcanvas.width, H = mcanvas.height;
      if (W < 8 || H < 8) return;
      mctx.clearRect(0, 0, W, H);
      mctx.fillStyle = '#ffffff';
      mctx.textAlign = 'center';
      mctx.textBaseline = 'middle';
      var txt = maskText;
      if (txt === '') {
        var now = new Date();
        txt = ('0' + now.getHours()).slice(-2) + ':' + ('0' + now.getMinutes()).slice(-2);
      }
      var n = txt.length;
      // 按短边定字号，保证任何窗口比例下都居中且比例合适
      var ratio = n <= 1 ? 0.50 : (n <= 2 ? 0.40 : (n <= 3 ? 0.30 : (n <= 4 ? 0.23 : 0.17)));
      var size = Math.max(24, Math.round(Math.min(W, H) * ratio));
      try { if ('letterSpacing' in mctx) mctx.letterSpacing = Math.round(size * 0.04) + 'px'; } catch (e) {}
      mctx.font = '800 ' + size + 'px system-ui, "Microsoft YaHei", sans-serif';
      mctx.fillText(txt, W / 2, H / 2);
      try { if ('letterSpacing' in mctx) mctx.letterSpacing = '0px'; } catch (e) {}
      gl.bindTexture(gl.TEXTURE_2D, maskTex);
      gl.pixelStorei(gl.UNPACK_FLIP_Y_WEBGL, true);
      gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, gl.RGBA, gl.UNSIGNED_BYTE, mcanvas);
      gl.pixelStorei(gl.UNPACK_FLIP_Y_WEBGL, false);
      gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR);
      gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.LINEAR);
      gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE);
      gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);
    }
    drawMask();

    // 交互状态
    var mouse = [0.5, 0.5];
    var mouseVel = [0, 0];
    var parallax = [0, 0];
    var motion = [0, 0];

    var sizeRetry = 0;
    function setSize() {
      var rect = container.getBoundingClientRect();
      var w = Math.round(rect.width);
      var h = Math.round(rect.height);
      // 容器可能还没完成布局（例如刚显示出来），这时先等比延后重试，避免画布被建成 0 尺寸而一片漆黑
      if (w < 4 || h < 4) {
        if (sizeRetry++ < 40) requestAnimationFrame(setSize);
        return;
      }
      sizeRetry = 0;
      var dpr = Math.min(maxDpr, window.devicePixelRatio || 1);
      var cw = Math.round(w * dpr), ch = Math.round(h * dpr);
      if (canvas.width !== cw || canvas.height !== ch) {
        canvas.width = cw; canvas.height = ch;
      }
      // 仿真分辨率：跟随画布（原版做法），再用总像素预算兜住性能
      var dprRaw = window.devicePixelRatio || 1;
      var scale = Math.max(0.4, Math.min(0.8, (1024 / Math.min(cw, ch)) * dprRaw));
      var sw = Math.round(cw * scale / 4) * 4;
      var sh = Math.round(ch * scale / 4) * 4;
      var px = sw * sh;
      if (px > simBudget) {
        var k = Math.sqrt(simBudget / px);
        sw = Math.max(256, Math.round(sw * k / 4) * 4);
        sh = Math.max(256, Math.round(sh * k / 4) * 4);
      }
      if (sw !== pressure.width || sh !== pressure.height) {
        [pressure, pressureTemp, velocity, velocityTemp, background, flowA, flowB].forEach(function (rt) {
          rt.allocate(sw, sh);
        });
        draw(pressure, prog.initializePressure, {});
        draw(flowA, prog.initializePressure, {});
        draw(flowB, prog.initializePressure, {});
        // 遮罩画布要跟着仿真分辨率走，否则文字会被放大变糊
        if (mcanvas.width !== sw || mcanvas.height !== sh) {
          mcanvas.width = sw;
          mcanvas.height = sh;
        }
        lastMaskKey = '__resize__';   // 强制下一帧重画文字
      }
    }

    function onPointer(x, y, dx, dy) {
      var rect = container.getBoundingClientRect();
      var nx = (x - rect.left) / Math.max(1, rect.width);
      var ny = 1.0 - (y - rect.top) / Math.max(1, rect.height);   // 转成 y 向上的 UV
      mouse[0] = nx; mouse[1] = ny;
      // 注意：UV 的 y 与屏幕 y 相反，纵向速度必须取反，否则拖拽方向会上下颠倒
      var vx = (dx / Math.max(1, rect.width)) * pressure.width;
      var vy = (-dy / Math.max(1, rect.width)) * pressure.height;
      // 限幅，避免快速甩动时把流体一下推飞
      var cap = pressure.width * 0.08;
      if (vx > cap) vx = cap; else if (vx < -cap) vx = -cap;
      if (vy > cap) vy = cap; else if (vy < -cap) vy = -cap;
      mouseVel[0] = vx; mouseVel[1] = vy;
    }

    var lastX = null, lastY = null;
    function onMouseMove(e) {
      var dx = lastX == null ? 0 : e.clientX - lastX;
      var dy = lastY == null ? 0 : e.clientY - lastY;
      lastX = e.clientX; lastY = e.clientY;
      onPointer(e.clientX, e.clientY, dx, dy);
      motion[0] += (e.movementX || dx) * 0.001 * parallaxStrength;
      motion[1] -= (e.movementY || dy) * 0.001 * parallaxStrength;
    }
    function onTouchMove(e) {
      if (!e.touches || !e.touches.length) return;
      var t = e.touches[0];
      var dx = lastX == null ? 0 : t.clientX - lastX;
      var dy = lastY == null ? 0 : t.clientY - lastY;
      lastX = t.clientX; lastY = t.clientY;
      onPointer(t.clientX, t.clientY, dx, dy);
      motion[0] += dx * 0.002 * parallaxStrength;
      motion[1] -= dy * 0.002 * parallaxStrength;
    }

    setSize();
    window.addEventListener('resize', setSize);
    window.addEventListener('mousemove', onMouseMove, { passive: true });
    window.addEventListener('touchmove', onTouchMove, { passive: true });

    var raf = 0;
    var alive = true;
    var running = true;

    function onVisibility() {
      running = document.visibilityState !== 'hidden';
      if (running && alive && !raf) raf = requestAnimationFrame(update);
    }
    document.addEventListener('visibilitychange', onVisibility);

    var frame = 0;
    var frameAcc = 0, frameCnt = 0, qualityStep = 0;
    function nowMs() { return (window.performance && performance.now) ? performance.now() : Date.now(); }
    function update() {
      raf = 0;
      if (!alive) return;
      var t0 = nowMs();
      frame++;
      // 文字遮罩每秒重画一次（时钟模式下才有意义）
      var key = maskText === '' ? String(Math.floor(Date.now() / 1000)) : maskText;
      if (key !== lastMaskKey) { lastMaskKey = key; drawMask(); }

      // 流场 ping-pong
      var flowRead = (frame % 2 === 0) ? flowA : flowB;
      var flowWrite = (frame % 2 === 0) ? flowB : flowA;
      draw(flowWrite, prog.flow, {
        prevMap: { tex: flowRead.tex },
        uMouse: mouse,
        uVelocity: mouseVel,
        uDissipation: 0.92,
        uFalloff: 0.12,
        uAspect: flowWrite.width / Math.max(1, flowWrite.height),
        uAlpha: flowStrength
      });
      mouseVel[0] = 0; mouseVel[1] = 0;

      var sim = [pressure.width, pressure.height];

      draw(velocityTemp, prog.fluidVelocity, {
        pressureMap: { tex: pressure.tex },
        velocityMap: { tex: velocity.tex },
        flowMap: { tex: flowWrite.tex },
        uSize: sim
      });

      for (var i = 0; i < iterations; i++) {
        draw(pressureTemp, prog.velocityToPressure, {
          velocityMap: { tex: velocityTemp.tex }, uSize: sim
        });
        draw(velocity, prog.velocityCorrection, {
          pressureMap: { tex: pressureTemp.tex }, velocityMap: { tex: velocityTemp.tex }, uSize: sim
        });
        draw(velocityTemp, prog.advection, {
          inputMap: { tex: velocity.tex }, velocityMap: { tex: velocity.tex }, uSize: sim
        });
        draw(pressureTemp, prog.advection, {
          inputMap: { tex: pressure.tex }, velocityMap: { tex: velocity.tex }, uSize: sim
        });
        draw(pressure, prog.reactionDiffusion, {
          pressureMap: { tex: pressureTemp.tex }, maskTexture: { tex: maskTex },
          feed0: 0.0540, kill0: 0.0616, uSize: sim
        });
      }

      draw(velocityTemp, prog.displayTexture, { textureMap: { tex: velocity.tex }, showAlpha: 0 });

      var nowD = new Date();
      var hands = [
        nowD.getHours() + nowD.getMinutes() / 60 + nowD.getSeconds() / 3600,
        nowD.getMinutes() + nowD.getSeconds() / 60 + nowD.getMilliseconds() / 60000,
        nowD.getSeconds() + nowD.getMilliseconds() / 1000
      ];

      // 视差缓动（带限幅，避免快速甩动时背景位移过大）
      parallax[0] += motion[0] * 0.1; parallax[1] += motion[1] * 0.1;
      parallax[0] *= 0.99; parallax[1] *= 0.99;
      if (parallax[0] > parallaxMax) parallax[0] = parallaxMax;
      else if (parallax[0] < -parallaxMax) parallax[0] = -parallaxMax;
      if (parallax[1] > parallaxMax) parallax[1] = parallaxMax;
      else if (parallax[1] < -parallaxMax) parallax[1] = -parallaxMax;
      motion[0] *= 0.8; motion[1] *= 0.8;

      draw(background, prog.backgroundClock, {
        uSize: sim, parallax: parallax, clockHands: hands,
        bgcolor: palette.bgcolor,
        circlecolor1: palette.circlecolor1,
        circlecolor2: palette.circlecolor2,
        circlecolor3: palette.circlecolor3
      });

      gl.bindFramebuffer(gl.FRAMEBUFFER, null);
      gl.viewport(0, 0, canvas.width, canvas.height);
      setUniforms(prog.glassShading, {
        pressureMap: { tex: pressure.tex },
        backgroundMap: { tex: background.tex },
        glassColor: glassColor,
        shadowFactor: shadowFactor,
        brightFactor: brightFactor,
        parallax: parallax,
        uSize: sim
      });
      gl.bindVertexArray(vao);
      gl.drawArrays(gl.TRIANGLES, 0, 3);
      gl.bindVertexArray(null);

      // 自适应降质：分辨率提高后若帧耗时偏高，自动减少迭代次数（最多降两次）
      frameAcc += nowMs() - t0;
      frameCnt++;
      if (frameCnt >= 45 && qualityStep < 2) {
        if (frameAcc / frameCnt > 26) {
          iterations = Math.max(4, iterations - 3);
          qualityStep++;
          if (window.console && console.info) console.info('[fluidglass] 帧耗时偏高，迭代次数降为 ' + iterations);
        }
        frameAcc = 0; frameCnt = 0;
      }

      if (running) raf = requestAnimationFrame(update);
    }

    // 先跑一帧验证没有 GL 错误，出错则回退
    try {
      update();
      var err = gl.getError();
      if (err !== gl.NO_ERROR) throw new Error('GL error ' + err);
      // 首帧没问题 → 淡入（下一帧再改，确保过渡生效）
      requestAnimationFrame(function () { canvas.style.opacity = '1'; });
    } catch (e) {
      alive = false;
      if (raf) cancelAnimationFrame(raf);
      window.removeEventListener('resize', setSize);
      document.removeEventListener('visibilitychange', onVisibility);
      if (canvas.parentNode) canvas.parentNode.removeChild(canvas);
      if (window.console) console.warn('[fluidglass] 初始化失败，已回退：', e.message);
      return null;
    }

    return {
      canvas: canvas,
      destroy: function () {
        alive = false;
        if (raf) cancelAnimationFrame(raf);
        window.removeEventListener('resize', setSize);
        window.removeEventListener('mousemove', onMouseMove);
        window.removeEventListener('touchmove', onTouchMove);
        document.removeEventListener('visibilitychange', onVisibility);
        if (canvas.parentNode) canvas.parentNode.removeChild(canvas);
      }
    };
  }

  global.FluidGlass = { init: init };
})(window);
