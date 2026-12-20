(function () {
  if (typeof window === 'undefined' || !document.createElement) return;
  if (document.getElementById('ark-snow-canvas')) return;

  var mq = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)');
  if (mq && mq.matches) return;

  var CONFIG = {
    desktopCount: 75,
    mobileCount: 38,
    mobileBreakpoint: 768,
    minSize: 1.0,
    maxSize: 3.4,
    minSpeed: 0.45,
    maxSpeed: 1.55,
    wind: 0.25,
    sway: 0.45,
    minOpacity: 0.25,
    maxOpacity: 0.85,
    zIndex: 35
  };

  var canvas = document.createElement('canvas');
  canvas.id = 'ark-snow-canvas';
  canvas.setAttribute('aria-hidden', 'true');
  canvas.style.cssText =
    'position:fixed;inset:0;width:100%;height:100%;pointer-events:none;z-index:' +
    CONFIG.zIndex +
    ';';

  var ctx = canvas.getContext('2d');
  if (!ctx) return;

  var width = 0;
  var height = 0;
  var dpr = 1;
  var flakes = [];
  var rafId = null;
  var lastTime = 0;
  var resizeTimer = null;

  function rand(min, max) {
    return min + Math.random() * (max - min);
  }

  function targetCount() {
    return width < CONFIG.mobileBreakpoint ? CONFIG.mobileCount : CONFIG.desktopCount;
  }

  function createFlake(initial) {
    var depth = Math.random();
    return {
      x: Math.random() * width,
      y: initial ? Math.random() * height : -10,
      r: CONFIG.minSize + depth * (CONFIG.maxSize - CONFIG.minSize),
      vy: CONFIG.minSpeed + depth * (CONFIG.maxSpeed - CONFIG.minSpeed),
      vx: CONFIG.wind * (0.4 + depth * 0.8),
      phase: Math.random() * Math.PI * 2,
      freq: rand(0.008, 0.022),
      swayAmp: CONFIG.sway * (0.5 + depth * 0.9),
      alpha: CONFIG.minOpacity + depth * (CONFIG.maxOpacity - CONFIG.minOpacity),
      soft: depth > 0.72
    };
  }

  function resize() {
    width = window.innerWidth;
    height = window.innerHeight;
    dpr = Math.min(window.devicePixelRatio || 1, 2);
    canvas.width = Math.floor(width * dpr);
    canvas.height = Math.floor(height * dpr);
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);

    var needed = targetCount();
    if (flakes.length === 0) {
      for (var i = 0; i < needed; i++) flakes.push(createFlake(true));
    } else if (flakes.length > needed) {
      flakes.length = needed;
    } else {
      while (flakes.length < needed) flakes.push(createFlake(true));
    }
  }

  function step(now) {
    if (document.hidden) {
      rafId = null;
      return;
    }
    var dt = lastTime ? Math.min((now - lastTime) / 16.6667, 2.5) : 1;
    lastTime = now;

    ctx.clearRect(0, 0, width, height);

    for (var i = 0; i < flakes.length; i++) {
      var f = flakes[i];
      f.phase += f.freq * dt;
      f.x += (f.vx + Math.sin(f.phase) * f.swayAmp) * dt;
      f.y += f.vy * dt;

      if (f.y > height + 10) {
        flakes[i] = createFlake(false);
        continue;
      }
      if (f.x > width + 10) f.x = -10;
      else if (f.x < -10) f.x = width + 10;

      ctx.beginPath();
      if (f.soft) {
        var g = ctx.createRadialGradient(f.x, f.y, 0, f.x, f.y, f.r * 1.9);
        g.addColorStop(0, 'rgba(255,255,255,' + f.alpha.toFixed(3) + ')');
        g.addColorStop(1, 'rgba(255,255,255,0)');
        ctx.fillStyle = g;
        ctx.arc(f.x, f.y, f.r * 1.9, 0, Math.PI * 2);
      } else {
        ctx.fillStyle = 'rgba(255,255,255,' + f.alpha.toFixed(3) + ')';
        ctx.arc(f.x, f.y, f.r, 0, Math.PI * 2);
      }
      ctx.fill();
    }

    rafId = window.requestAnimationFrame(step);
  }

  function start() {
    resize();
    if (!rafId && !document.hidden) {
      lastTime = 0;
      rafId = window.requestAnimationFrame(step);
    }
  }

  function mount() {
    if (!document.body) return;
    document.body.appendChild(canvas);
    start();
  }

  function onResize() {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(resize, 150);
  }

  function onVisibility() {
    if (document.hidden) {
      if (rafId) {
        window.cancelAnimationFrame(rafId);
        rafId = null;
      }
    } else if (!rafId) {
      lastTime = 0;
      rafId = window.requestAnimationFrame(step);
    }
  }

  function onMotionChange(e) {
    if (e.matches) {
      if (rafId) {
        window.cancelAnimationFrame(rafId);
        rafId = null;
      }
      window.removeEventListener('resize', onResize);
      document.removeEventListener('visibilitychange', onVisibility);
      if (canvas.parentNode) canvas.parentNode.removeChild(canvas);
    }
  }

  window.addEventListener('resize', onResize, { passive: true });
  document.addEventListener('visibilitychange', onVisibility);
  if (mq && mq.addEventListener) mq.addEventListener('change', onMotionChange);

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
  } else {
    mount();
  }
})();
