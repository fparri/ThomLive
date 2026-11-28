/* ThomLive local Leaflet-compatible lite runtime.
   Implements the subset of Leaflet used by this PWA, so the map shell is self-hosted and cacheable. */
(function (global) {
  'use strict';

  const TILE_SIZE = 256;
  const SUBDOMAINS = ['a', 'b', 'c'];

  function clamp(value, min, max) { return Math.max(min, Math.min(max, value)); }
  function toLatLng(value) { return { lat: Number(value[0]), lng: Number(value[1]) }; }
  function project(lat, lng, zoom) {
    const sin = Math.sin((clamp(lat, -85.05112878, 85.05112878) * Math.PI) / 180);
    const scale = TILE_SIZE * (2 ** zoom);
    return {
      x: ((lng + 180) / 360) * scale,
      y: (0.5 - Math.log((1 + sin) / (1 - sin)) / (4 * Math.PI)) * scale,
    };
  }
  function unproject(x, y, zoom) {
    const scale = TILE_SIZE * (2 ** zoom);
    const lng = (x / scale) * 360 - 180;
    const n = Math.PI - (2 * Math.PI * y) / scale;
    const lat = (180 / Math.PI) * Math.atan(0.5 * (Math.exp(n) - Math.exp(-n)));
    return { lat, lng };
  }
  function elementFromPopupContent(content) {
    const wrap = document.createElement('div');
    if (content instanceof Node) wrap.append(content.cloneNode(true));
    else wrap.textContent = String(content || '');
    return wrap;
  }

  class MapLite {
    constructor(container, options = {}) {
      this.container = typeof container === 'string' ? document.getElementById(container) : container;
      this.options = options;
      this.center = { lat: 0, lng: 0 };
      this.zoom = 9;
      this.minZoom = Number(options.minZoom || 1);
      this.maxZoom = Number(options.maxZoom || 18);
      this.layers = [];
      this.popup = null;
      this.container.classList.add('leaflet-container', 'tl-leaflet-lite');
      this.container.tabIndex = this.container.tabIndex >= 0 ? this.container.tabIndex : 0;
      this.tilePane = document.createElement('div');
      this.overlayPane = document.createElement('div');
      this.popupPane = document.createElement('div');
      this.tilePane.className = 'tl-tile-pane';
      this.overlayPane.className = 'tl-overlay-pane';
      this.popupPane.className = 'tl-popup-pane';
      this.container.append(this.tilePane, this.overlayPane, this.popupPane);
      this.bindInteraction();
      window.addEventListener('resize', () => this.render());
    }
    addLayer(layer) {
      if (!this.layers.includes(layer)) this.layers.push(layer);
      layer._map = this;
      if (typeof layer.onAdd === 'function') layer.onAdd(this);
      this.render();
      return this;
    }
    removeLayer(layer) {
      this.layers = this.layers.filter((candidate) => candidate !== layer);
      if (typeof layer.onRemove === 'function') layer.onRemove(this);
      layer._map = null;
      this.render();
      return this;
    }
    setView(latLng, zoom) {
      const next = toLatLng(latLng);
      this.center = next;
      if (zoom !== undefined) this.zoom = clamp(Math.round(Number(zoom)), this.minZoom, this.maxZoom);
      this.render();
      return this;
    }
    fitBounds(bounds, options = {}) {
      const size = this.size();
      const padding = Array.isArray(options.padding) ? options.padding : [24, 24];
      const innerWidth = Math.max(120, size.width - padding[0] * 2);
      const innerHeight = Math.max(120, size.height - padding[1] * 2);
      let bestZoom = clamp(options.maxZoom ? Number(options.maxZoom) : 18, 1, 18);
      for (let z = bestZoom; z >= 1; z -= 1) {
        const nw = project(bounds.north, bounds.west, z);
        const se = project(bounds.south, bounds.east, z);
        if (Math.abs(se.x - nw.x) <= innerWidth && Math.abs(se.y - nw.y) <= innerHeight) {
          bestZoom = z;
          break;
        }
      }
      const nw = project(bounds.north, bounds.west, bestZoom);
      const se = project(bounds.south, bounds.east, bestZoom);
      this.center = unproject((nw.x + se.x) / 2, (nw.y + se.y) / 2, bestZoom);
      this.zoom = bestZoom;
      this.render();
      return this;
    }
    invalidateSize() { this.render(); return this; }
    size() {
      const rect = this.container.getBoundingClientRect();
      return { width: rect.width || this.container.clientWidth || 640, height: rect.height || this.container.clientHeight || 360 };
    }
    containerPoint(event) {
      const rect = this.container.getBoundingClientRect();
      return {
        x: Number(event.clientX) - rect.left,
        y: Number(event.clientY) - rect.top,
      };
    }
    setZoom(zoom, point = null) {
      const nextZoom = clamp(Math.round(Number(zoom)), this.minZoom, this.maxZoom);
      if (nextZoom === this.zoom) return this;
      if (!point) {
        this.zoom = nextZoom;
        this.render();
        return this;
      }
      const size = this.size();
      const beforeCenterPx = project(this.center.lat, this.center.lng, this.zoom);
      const beforeWorld = {
        x: beforeCenterPx.x + point.x - size.width / 2,
        y: beforeCenterPx.y + point.y - size.height / 2,
      };
      const fixedLatLng = unproject(beforeWorld.x, beforeWorld.y, this.zoom);
      const fixedWorldAfter = project(fixedLatLng.lat, fixedLatLng.lng, nextZoom);
      const nextCenterPx = {
        x: fixedWorldAfter.x - point.x + size.width / 2,
        y: fixedWorldAfter.y - point.y + size.height / 2,
      };
      this.zoom = nextZoom;
      this.center = unproject(nextCenterPx.x, nextCenterPx.y, nextZoom);
      this.render();
      return this;
    }
    panBy(dx, dy) {
      const centerPx = project(this.center.lat, this.center.lng, this.zoom);
      this.center = unproject(centerPx.x - Number(dx), centerPx.y - Number(dy), this.zoom);
      this.render();
      return this;
    }
    bindInteraction() {
      let drag = null;
      if (this.options.scrollWheelZoom !== false) {
        this.container.addEventListener('wheel', (event) => {
          event.preventDefault();
          const direction = event.deltaY < 0 ? 1 : -1;
          this.setZoom(this.zoom + direction, this.containerPoint(event));
        }, { passive: false });
      }
      if (this.options.dragging !== false) {
        this.container.addEventListener('pointerdown', (event) => {
          if (event.button !== undefined && event.button !== 0) return;
          const target = event.target;
          if (target && target.closest && target.closest('button, a, input, select, textarea')) return;
          event.preventDefault();
          this.container.setPointerCapture?.(event.pointerId);
          const centerPx = project(this.center.lat, this.center.lng, this.zoom);
          drag = { id: event.pointerId, x: event.clientX, y: event.clientY, centerPx };
          this.container.classList.add('is-dragging');
        });
        this.container.addEventListener('pointermove', (event) => {
          if (!drag || drag.id !== event.pointerId) return;
          event.preventDefault();
          const dx = event.clientX - drag.x;
          const dy = event.clientY - drag.y;
          this.center = unproject(drag.centerPx.x - dx, drag.centerPx.y - dy, this.zoom);
          this.render();
        });
        const endDrag = (event) => {
          if (!drag || (event.pointerId !== undefined && drag.id !== event.pointerId)) return;
          this.container.releasePointerCapture?.(event.pointerId);
          drag = null;
          this.container.classList.remove('is-dragging');
        };
        this.container.addEventListener('pointerup', endDrag);
        this.container.addEventListener('pointercancel', endDrag);
        this.container.addEventListener('pointerleave', endDrag);
      }
      this.container.addEventListener('dblclick', (event) => {
        event.preventDefault();
        this.setZoom(this.zoom + 1, this.containerPoint(event));
      });
      this.container.addEventListener('keydown', (event) => {
        if (event.key === '+' || event.key === '=') { event.preventDefault(); this.setZoom(this.zoom + 1); }
        if (event.key === '-' || event.key === '_') { event.preventDefault(); this.setZoom(this.zoom - 1); }
      });
    }
    latLngToContainerPoint(latLng) {
      const size = this.size();
      const centerPx = project(this.center.lat, this.center.lng, this.zoom);
      const point = project(Number(latLng.lat), Number(latLng.lng), this.zoom);
      return { x: point.x - centerPx.x + size.width / 2, y: point.y - centerPx.y + size.height / 2 };
    }
    openPopup(content, latLng) {
      this.closePopup();
      const point = this.latLngToContainerPoint(toLatLng(latLng));
      const popup = document.createElement('div');
      popup.className = 'tl-popup';
      popup.style.left = `${point.x}px`;
      popup.style.top = `${point.y}px`;
      popup.append(elementFromPopupContent(content));
      this.popupPane.append(popup);
      this.popup = { element: popup, content, latLng: toLatLng(latLng) };
    }
    closePopup() {
      if (this.popup && this.popup.element) this.popup.element.remove();
      this.popup = null;
    }
    render() {
      for (const layer of this.layers) {
        if (typeof layer.render === 'function') layer.render(this);
      }
      if (this.popup) {
        const saved = this.popup;
        this.closePopup();
        this.openPopup(saved.content, [saved.latLng.lat, saved.latLng.lng]);
      }
    }
  }

  class TileLayerLite {
    constructor(url, options = {}) { this.url = url; this.options = options; this.tiles = new Map(); }
    addTo(map) { map.addLayer(this); return this; }
    onAdd(map) { this._map = map; this.element = map.tilePane; }
    render(map) {
      const size = map.size();
      const centerPx = project(map.center.lat, map.center.lng, map.zoom);
      const startX = Math.floor((centerPx.x - size.width / 2) / TILE_SIZE) - 1;
      const endX = Math.floor((centerPx.x + size.width / 2) / TILE_SIZE) + 1;
      const startY = Math.floor((centerPx.y - size.height / 2) / TILE_SIZE) - 1;
      const endY = Math.floor((centerPx.y + size.height / 2) / TILE_SIZE) + 1;
      const max = 2 ** map.zoom;
      const keep = new Set();
      for (let x = startX; x <= endX; x += 1) {
        for (let y = startY; y <= endY; y += 1) {
          if (y < 0 || y >= max) continue;
          const wrappedX = ((x % max) + max) % max;
          const key = `${map.zoom}:${wrappedX}:${y}`;
          keep.add(key);
          let img = this.tiles.get(key);
          if (!img) {
            img = document.createElement('img');
            img.alt = '';
            img.decoding = 'async';
            const s = SUBDOMAINS[Math.abs(wrappedX + y) % SUBDOMAINS.length];
            img.src = this.url.replace('{s}', s).replace('{z}', map.zoom).replace('{x}', wrappedX).replace('{y}', y);
            this.tiles.set(key, img);
            this.element.append(img);
          }
          img.style.left = `${Math.round(x * TILE_SIZE - centerPx.x + size.width / 2)}px`;
          img.style.top = `${Math.round(y * TILE_SIZE - centerPx.y + size.height / 2)}px`;
        }
      }
      for (const [key, img] of this.tiles.entries()) {
        if (!keep.has(key)) { img.remove(); this.tiles.delete(key); }
      }
    }
  }

  class LayerGroupLite {
    constructor(layers = []) { this.layers = layers; }
    addTo(map) { map.addLayer(this); return this; }
    addLayer(layer) { this.layers.push(layer); layer._group = this; if (this._map) { layer.onAdd?.(this._map); this._map.render(); } return this; }
    removeLayer(layer) { this.layers = this.layers.filter((candidate) => candidate !== layer); layer.onRemove?.(this._map); return this; }
    clearLayers() { for (const layer of this.layers) layer.onRemove?.(this._map); this.layers = []; if (this._map) this._map.closePopup(); }
    onAdd(map) { this._map = map; for (const layer of this.layers) layer.onAdd?.(map); }
    onRemove(map) { for (const layer of this.layers) layer.onRemove?.(map); this._map = null; }
    render(map) { for (const layer of this.layers) layer.render?.(map); }
  }

  class MarkerLite {
    constructor(latLng, options = {}) { this.latLng = toLatLng(latLng); this.options = options; this.popupContent = null; }
    addTo(target) { if (target.addLayer) target.addLayer(this); return this; }
    bindPopup(content) { this.popupContent = content; return this; }
    onAdd(map) {
      this._map = map;
      this.element = document.createElement('button');
      this.element.type = 'button';
      this.element.className = 'tl-marker';
      this.element.style.border = '0';
      this.element.style.background = 'transparent';
      this.element.style.padding = '0';
      this.element.style.zIndex = String(this.options.zIndexOffset || 500);
      if (this.options.icon && this.options.icon.html) this.element.innerHTML = this.options.icon.html;
      else this.element.textContent = '●';
      this.element.addEventListener('click', (event) => { event.stopPropagation(); if (this.popupContent) map.openPopup(this.popupContent, [this.latLng.lat, this.latLng.lng]); });
      map.overlayPane.append(this.element);
    }
    onRemove() { this.element?.remove(); }
    render(map) {
      if (!this.element) return;
      const point = map.latLngToContainerPoint(this.latLng);
      this.element.style.left = `${point.x}px`;
      this.element.style.top = `${point.y}px`;
    }
  }

  class CircleMarkerLite extends MarkerLite {
    onAdd(map) {
      this._map = map;
      this.element = document.createElement('button');
      this.element.type = 'button';
      this.element.className = `tl-circle-marker ${this.options.className || ''}`;
      this.element.style.width = `${(this.options.radius || 10) * 2}px`;
      this.element.style.height = `${(this.options.radius || 10) * 2}px`;
      this.element.style.border = `${this.options.weight || 2}px solid ${this.options.color || '#fff'}`;
      this.element.style.background = this.options.fillColor || '#0ea5e9';
      this.element.style.opacity = String(this.options.opacity ?? 1);
      this.element.style.cursor = 'pointer';
      this.element.setAttribute('aria-label', 'Apri dettaglio località');
      this.element.addEventListener('click', (event) => { event.stopPropagation(); if (this.popupContent) map.openPopup(this.popupContent, [this.latLng.lat, this.latLng.lng]); });
      map.overlayPane.append(this.element);
    }
  }

  class HeatLayerLite {
    constructor(points, options = {}) { this.points = points || []; this.options = options; }
    addTo(map) { map.addLayer(this); return this; }
    onAdd(map) {
      this._map = map;
      this.canvas = document.createElement('canvas');
      this.canvas.className = 'tl-heat-layer';
      map.overlayPane.append(this.canvas);
    }
    onRemove() { this.canvas?.remove(); }
    render(map) {
      if (!this.canvas) return;
      const size = map.size();
      const ratio = window.devicePixelRatio || 1;
      this.canvas.width = Math.round(size.width * ratio);
      this.canvas.height = Math.round(size.height * ratio);
      this.canvas.style.width = `${size.width}px`;
      this.canvas.style.height = `${size.height}px`;
      const ctx = this.canvas.getContext('2d');
      ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
      ctx.clearRect(0, 0, size.width, size.height);
      const radius = Number(this.options.radius || 34);
      for (const row of this.points) {
        const p = map.latLngToContainerPoint({ lat: Number(row[0]), lng: Number(row[1]) });
        const intensity = clamp(Number(row[2] || 0.4), 0.2, 1);
        const gradient = ctx.createRadialGradient(p.x, p.y, 1, p.x, p.y, radius);
        gradient.addColorStop(0, `rgba(220,38,38,${0.34 * intensity})`);
        gradient.addColorStop(0.5, `rgba(249,115,22,${0.22 * intensity})`);
        gradient.addColorStop(1, 'rgba(249,115,22,0)');
        ctx.fillStyle = gradient;
        ctx.beginPath();
        ctx.arc(p.x, p.y, radius, 0, Math.PI * 2);
        ctx.fill();
      }
    }
  }

  function latLngBounds(latLngs) {
    const rows = latLngs.map(toLatLng);
    return rows.reduce((bounds, point) => ({
      north: Math.max(bounds.north, point.lat), south: Math.min(bounds.south, point.lat),
      east: Math.max(bounds.east, point.lng), west: Math.min(bounds.west, point.lng),
    }), { north: -90, south: 90, east: -180, west: 180 });
  }

  const L = {
    map: (container, options) => new MapLite(container, options),
    tileLayer: (url, options) => new TileLayerLite(url, options),
    layerGroup: (layers) => new LayerGroupLite(layers),
    marker: (latLng, options) => new MarkerLite(latLng, options),
    circleMarker: (latLng, options) => new CircleMarkerLite(latLng, options),
    divIcon: (options) => options || {},
    heatLayer: (points, options) => new HeatLayerLite(points, options),
    latLngBounds,
    control: {
      zoom: () => ({
        addTo(map) {
          const wrap = document.createElement('div');
          wrap.className = 'leaflet-control-zoom';
          const plus = document.createElement('button');
          plus.type = 'button'; plus.textContent = '+'; plus.setAttribute('aria-label', 'Zoom avanti');
          const minus = document.createElement('button');
          minus.type = 'button'; minus.textContent = '−'; minus.setAttribute('aria-label', 'Zoom indietro');
          plus.addEventListener('click', () => map.setZoom(map.zoom + 1));
          minus.addEventListener('click', () => map.setZoom(map.zoom - 1));
          wrap.append(plus, minus);
          map.container.append(wrap);
          return this;
        },
      }),
    },
  };

  global.L = L;
}(window));
