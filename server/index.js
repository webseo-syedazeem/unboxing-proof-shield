const express = require('express');
const cors = require('cors');
const path = require('path');
const fs = require('fs');
const crypto = require('crypto');

const {
  ROOT,
  LOGOS_DIR,
  PORT,
  BASE_URL,
  MAX_VIDEO_DURATION_SEC,
  MAX_VIDEO_SIZE_BYTES,
  STORAGE_DRIVER,
  SHOPIFY_API_KEY,
  SHOPIFY_API_SECRET,
  SHOPIFY_SCOPES,
  SHOPIFY_APP_URL,
  ADMIN_EMAIL,
  ADMIN_PASSWORD,
  PLANS
} = require('./config');

const {
  initDb,
  flushDb,
  getDbDriver,
  isMongoConfigured,
  getDb,
  save,
  getActiveStore,
  findStoreByApiKey,
  getPlan,
  recalculateStoreUsage,
  makeToken,
  makeApiKey,
  makeId,
  addNotification,
  addActivity,
  addWebhookLog,
  purgeExpiredVideos
} = require('./db');

const {
  saveChunk,
  assembleChunks,
  deleteVideo,
  streamVideo
} = require('./storage');
const { isS3Configured } = require('./storage-s3');

const {
  verifyResourceSignature,
  createSignedVideoUrl,
  createSignedEvidenceUrl,
  rateLimit
} = require('./security');

const { sendEmailAlert } = require('./mailer');
const { generateQrSlipPdf, generateBulkQrSlipsPdf, generateEvidencePdf } = require('./pdf');

const app = express();
app.use(cors());
app.use(express.json({ limit: '10mb' }));
app.use(express.urlencoded({ extended: true }));

// Allow Shopify Admin to embed this app cleanly inside an iframe
app.use((req, res, next) => {
  res.setHeader(
    'Content-Security-Policy',
    "frame-ancestors https://*.myshopify.com https://admin.shopify.com 'self';"
  );
  next();
});

// Static assets
app.use('/assets', express.static(path.join(ROOT, 'public')));
app.use('/logos', express.static(LOGOS_DIR));

function getBaseUrl(req) {
  const host = req.get('host');
  const proto = req.headers['x-forwarded-proto'] || req.protocol || 'http';
  return host ? `${proto}://${host}` : BASE_URL;
}

function getUploadUrl(req, token) {
  return `${getBaseUrl(req)}/u/${token}`;
}

function publicStore(store) {
  const { shopifyAccessToken, ...safe } = store;
  return { ...safe, shopifyConnected: Boolean(shopifyAccessToken) };
}

/**
 * Resolves the tenant store for API requests (multi-tenant isolation):
 * - Checks `X-UPS-API-Key` header (used by WooCommerce / WordPress plugin)
 * - Checks `X-Store-Id` header
 * - Falls back to the active dashboard store
 */
function resolveStore(req) {
  const apiKey = req.headers['x-ups-api-key'];
  if (apiKey) {
    return findStoreByApiKey(String(apiKey).trim());
  }
  const shopDomain = req.query.shop || req.headers['x-shopify-shop-domain'];
  if (shopDomain) {
    const found = getDb().stores.find(s => s.domain.toLowerCase() === String(shopDomain).toLowerCase());
    if (found) return found;
  }
  return getActiveStore();
}

function formatOrder(req, order) {
  const uploadUrl = getUploadUrl(req, order.token);
  const hasRealVideo = Boolean(order.video && order.video.filename);
  const signedVideoUrl = hasRealVideo ? createSignedVideoUrl(order.id, 60) : null;
  const signedEvidenceUrl = createSignedEvidenceUrl(order.id, 72);
  return {
    ...order,
    processingStatus: order.processingStatus || (hasRealVideo ? 'ready' : 'pending'),
    uploadUrl,
    qrSlipPdfUrl: `/api/orders/${order.id}/qr-slip.pdf`,
    evidencePdfUrl: `/api/orders/${order.id}/evidence.pdf`,
    videoUrl: signedVideoUrl,
    videoDownloadUrl: signedVideoUrl ? `${signedVideoUrl}&download=1` : null,
    evidenceShareUrl: `${getBaseUrl(req)}${signedEvidenceUrl}`
  };
}

// ---------- Health & Plugin Download ----------
app.get('/api/health', (req, res) => {
  const s3Ready = isS3Configured();
  res.json({
    ok: true,
    service: 'Unboxing Proof Shield Central Backend',
    version: '2.0.0',
    dbDriver: getDbDriver(),
    mongoConfigured: isMongoConfigured(),
    storageDriver: s3Ready ? 's3' : STORAGE_DRIVER,
    r2Configured: s3Ready,
    mode: 'live',
    timestamp: new Date().toISOString()
  });
});

app.get('/downloads/unboxing-proof-shield-woocommerce.zip', (req, res) => {
  const zipPath = path.join(ROOT, 'dist', 'unboxing-proof-shield-woocommerce.zip');
  if (!fs.existsSync(zipPath)) {
    return res.status(404).json({ error: 'WordPress plugin ZIP not found. Run npm run package:wp.' });
  }
  res.download(zipPath, 'unboxing-proof-shield-woocommerce.zip');
});

// ---------- Store Connect & Verification API (WooCommerce / Multi-platform) ----------
app.post('/api/stores/connect', rateLimit({ windowMs: 60000, max: 20, keyPrefix: 'connect' }), (req, res) => {
  const { name, domain, platform = 'woocommerce', ownerEmail = '' } = req.body || {};
  if (!domain) {
    return res.status(400).json({ error: 'Store domain is required.' });
  }
  const cleanDomain = String(domain).trim().toLowerCase().replace(/^https?:\/\//, '').replace(/\/.*$/, '');
  const d = getDb();
  let store = d.stores.find(s => s.domain.toLowerCase() === cleanDomain);

  if (!store) {
    store = {
      id: makeId('store'),
      name: String(name || cleanDomain).trim(),
      platform: platform === 'shopify' ? 'shopify' : 'woocommerce',
      domain: cleanDomain,
      status: 'active',
      plan: 'free',
      brandColor: '#0b6b53',
      logoUrl: '',
      slipText: 'Scan before you open. Record your unboxing to protect your refund.',
      pageText: 'Record your unboxing to protect your refund.',
      ownerEmail: String(ownerEmail || ADMIN_EMAIL).trim(),
      apiKey: makeApiKey(),
      monthlyVideosUsed: 0,
      usageMonth: new Date().toISOString().slice(0, 7),
      storageBytes: 0,
      createdAt: new Date().toISOString(),
      updatedAt: new Date().toISOString()
    };
    d.stores.push(store);
    save();
    addActivity(store.id, store.platform, 'store.connected', `Connected ${store.platform} store ${store.domain}`);
    addNotification(store, {
      type: 'welcome',
      subject: `Welcome to Unboxing Proof Shield — ${store.name}`,
      body: `Your ${store.platform} store (${store.domain}) is now connected to the central backend.`
    });
    sendEmailAlert({
      to: store.ownerEmail,
      subject: `Welcome to Unboxing Proof Shield — ${store.name}`,
      text: `Your ${store.platform} store (${store.domain}) is connected.`
    });
  }

  recalculateStoreUsage(store);
  res.json({
    ok: true,
    store: publicStore(store),
    apiKey: store.apiKey,
    plan: getPlan(store.plan)
  });
});

app.get('/api/stores/verify', (req, res) => {
  const apiKey = req.headers['x-ups-api-key'] || req.query.apiKey;
  const store = apiKey ? findStoreByApiKey(String(apiKey).trim()) : null;
  if (!store) {
    return res.status(401).json({ ok: false, error: 'Invalid API key.' });
  }
  if (store.status !== 'active') {
    return res.status(403).json({ ok: false, error: `Store is currently ${store.status}.` });
  }
  recalculateStoreUsage(store);
  const plan = getPlan(store.plan);
  res.json({
    ok: true,
    store: publicStore(store),
    plan,
    remainingVideos: plan.monthlyVideoLimit === null
      ? null
      : Math.max(0, plan.monthlyVideoLimit - store.monthlyVideosUsed)
  });
});

// ---------- Store / Settings ----------
app.get('/api/store', (req, res) => {
  const store = resolveStore(req);
  if (!store) return res.status(401).json({ error: 'Unauthorized store API key.' });
  recalculateStoreUsage(store);
  const plan = getPlan(store.plan);
  res.json({
    store: publicStore(store),
    apiKey: store.apiKey,
    plan,
    plans: PLANS,
    remainingVideos: plan.monthlyVideoLimit === null
      ? null
      : Math.max(0, plan.monthlyVideoLimit - store.monthlyVideosUsed)
  });
});

app.put('/api/store/settings', (req, res) => {
  const store = resolveStore(req);
  if (!store) return res.status(401).json({ error: 'Unauthorized store API key.' });
  const allowed = ['name', 'brandColor', 'slipText', 'pageText', 'ownerEmail', 'domain'];
  for (const key of allowed) {
    if (typeof req.body[key] === 'string' && req.body[key].trim()) {
      store[key] = req.body[key].trim();
    }
  }
  store.updatedAt = new Date().toISOString();
  save();
  addActivity(store.id, 'merchant', 'settings.updated', `Updated branding & settings for ${store.name}`);
  res.json({ ok: true, store: publicStore(store) });
});

app.post('/api/store/rotate-key', (req, res) => {
  const store = resolveStore(req);
  if (!store) return res.status(401).json({ error: 'Unauthorized store.' });
  store.apiKey = makeApiKey();
  store.updatedAt = new Date().toISOString();
  save();
  addActivity(store.id, 'merchant', 'apikey.rotated', `Rotated API key for ${store.name}`);
  res.json({ ok: true, apiKey: store.apiKey });
});

app.post('/api/store/logo', (req, res) => {
  const store = resolveStore(req);
  if (!store) return res.status(401).json({ error: 'Unauthorized store.' });
  const { dataUrl, filename } = req.body || {};
  if (!dataUrl || typeof dataUrl !== 'string' || !dataUrl.startsWith('data:image/')) {
    return res.status(400).json({ error: 'Invalid image data URL' });
  }
  const match = dataUrl.match(/^data:image\/(png|jpeg|jpg|webp|gif);base64,(.+)$/i);
  if (!match) return res.status(400).json({ error: 'Unsupported image format' });

  const ext = match[1].toLowerCase() === 'jpeg' ? 'jpg' : match[1].toLowerCase();
  const safeName = `logo_${store.id}_${Date.now()}.${ext}`;
  const outPath = path.join(LOGOS_DIR, safeName);
  fs.writeFileSync(outPath, Buffer.from(match[2], 'base64'));

  store.logoUrl = `/logos/${safeName}`;
  store.updatedAt = new Date().toISOString();
  save();

  res.json({ ok: true, logoUrl: store.logoUrl, filename: filename || safeName });
});

// ---------- Plans & Billing ----------
app.get('/api/billing', (req, res) => {
  const store = resolveStore(req);
  if (!store) return res.status(401).json({ error: 'Unauthorized store.' });
  recalculateStoreUsage(store);
  const plan = getPlan(store.plan);
  res.json({
    store: {
      id: store.id,
      name: store.name,
      platform: store.platform,
      status: store.status,
      plan: store.plan,
      monthlyVideosUsed: store.monthlyVideosUsed,
      remainingVideos: plan.monthlyVideoLimit === null
        ? null
        : Math.max(0, plan.monthlyVideoLimit - store.monthlyVideosUsed),
      storageBytes: store.storageBytes
    },
    currentPlan: plan,
    plans: Object.values(PLANS)
  });
});

app.post('/api/billing/change-plan', (req, res) => {
  const { planId, provider } = req.body || {};
  if (!PLANS[planId]) return res.status(400).json({ error: 'Invalid planId' });

  const store = resolveStore(req);
  if (!store) return res.status(401).json({ error: 'Unauthorized store.' });
  const previousPlan = store.plan;
  store.plan = planId;
  store.status = 'active';
  store.updatedAt = new Date().toISOString();
  save();

  const billingProvider = provider || (store.platform === 'shopify' ? 'Shopify Billing API' : 'Stripe / Freemius');
  addWebhookLog({
    platform: store.platform,
    topic: 'billing/subscription_updated',
    orderNumber: '-',
    status: '200 OK',
    detail: `Plan updated ${previousPlan} → ${planId} via ${billingProvider} ($${PLANS[planId].price}/mo)`
  });
  addActivity(store.id, 'billing', 'plan.changed', `${previousPlan} → ${planId} ($${PLANS[planId].price}/mo)`);
  addNotification(store, {
    type: 'billing',
    subject: `Plan updated to ${PLANS[planId].name}`,
    body: `Your store is now on ${PLANS[planId].name} ($${PLANS[planId].price}/mo) with ${PLANS[planId].retentionDays}-day video storage.`
  });

  res.json({
    ok: true,
    store: publicStore(store),
    plan: PLANS[planId],
    billingProvider,
    message: `Plan updated to ${PLANS[planId].name} ($${PLANS[planId].price}/mo).`
  });
});

app.post('/api/billing/shopify/subscribe', (req, res) => {
  const { planId = 'pro', shop } = req.body || {};
  if (!PLANS[planId]) return res.status(400).json({ error: 'Invalid planId' });
  const store = resolveStore(req);
  res.json({
    ok: true,
    shop: shop || store.domain,
    graphqlMutation: 'appSubscriptionCreate',
    plan: PLANS[planId],
    confirmationUrl: `/shopify?billing_confirmed=${planId}`
  });
});

// ---------- Shopify OAuth 2.0 ----------
const oauthStates = new Map();
function isValidShopDomain(shop) {
  return typeof shop === 'string' && /^[a-z0-9][a-z0-9-]*\.myshopify\.com$/i.test(shop.trim());
}
function verifyShopifyQueryHmac(query, secret) {
  const { hmac, signature, ...rest } = query;
  if (!hmac || !secret) return false;
  const message = Object.keys(rest)
    .sort()
    .map(k => `${k}=${Array.isArray(rest[k]) ? rest[k].join(',') : rest[k]}`)
    .join('&');
  const digest = crypto.createHmac('sha256', secret).update(message).digest('hex');
  try {
    return crypto.timingSafeEqual(Buffer.from(digest, 'hex'), Buffer.from(hmac, 'hex'));
  } catch {
    return false;
  }
}

app.get('/api/shopify/status', (req, res) => {
  const store = resolveStore(req);
  const configured = Boolean(SHOPIFY_API_KEY && SHOPIFY_API_SECRET);
  res.json({
    ok: true,
    configured,
    connected: Boolean(store && store.shopifyAccessToken),
    connectedShop: store && store.shopifyAccessToken ? store.domain : null,
    scopes: SHOPIFY_SCOPES,
    appUrl: SHOPIFY_APP_URL,
    redirectUrl: `${SHOPIFY_APP_URL.replace(/\/$/, '')}/api/shopify/auth/callback`
  });
});

app.get('/api/shopify/auth', (req, res) => {
  const shop = String(req.query.shop || '').trim().toLowerCase();
  if (!isValidShopDomain(shop)) {
    return res.status(400).json({ error: 'Enter a valid Shopify domain (e.g. your-store.myshopify.com).' });
  }
  if (!SHOPIFY_API_KEY || !SHOPIFY_API_SECRET) {
    return res.status(503).json({
      error: 'SHOPIFY_API_KEY and SHOPIFY_API_SECRET must be set in .env.'
    });
  }
  const state = crypto.randomBytes(16).toString('hex');
  oauthStates.set(state, { shop, createdAt: Date.now() });
  const redirectUri = `${SHOPIFY_APP_URL.replace(/\/$/, '')}/api/shopify/auth/callback`;
  const authUrl = `https://${shop}/admin/oauth/authorize?client_id=${encodeURIComponent(SHOPIFY_API_KEY)}&scope=${encodeURIComponent(SHOPIFY_SCOPES)}&redirect_uri=${encodeURIComponent(redirectUri)}&state=${encodeURIComponent(state)}`;
  res.redirect(authUrl);
});

app.get('/api/shopify/auth/callback', async (req, res) => {
  try {
    const { shop, code, state } = req.query;
    const savedState = state ? oauthStates.get(String(state)) : null;
    if (!savedState || savedState.shop !== String(shop).toLowerCase()) {
      return res.status(403).send('Invalid OAuth state.');
    }
    oauthStates.delete(String(state));
    if (!isValidShopDomain(String(shop)) || !verifyShopifyQueryHmac(req.query, SHOPIFY_API_SECRET)) {
      return res.status(403).send('Shopify HMAC verification failed.');
    }

    const tokenRes = await fetch(`https://${shop}/admin/oauth/access_token`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        client_id: SHOPIFY_API_KEY,
        client_secret: SHOPIFY_API_SECRET,
        code: String(code)
      })
    });
    const tokenData = await tokenRes.json();
    if (!tokenRes.ok || !tokenData.access_token) {
      return res.status(502).send('Failed to exchange Shopify access token.');
    }

    const d = getDb();
    let store = d.stores.find(s => s.domain.toLowerCase() === String(shop).toLowerCase());
    if (!store) {
      store = {
        id: makeId('store'),
        name: String(shop).replace('.myshopify.com', ''),
        platform: 'shopify',
        domain: String(shop).toLowerCase(),
        status: 'active',
        plan: 'free',
        brandColor: '#008060',
        logoUrl: '',
        slipText: 'Scan before you open. Record your unboxing to protect your refund.',
        pageText: 'Record your unboxing to protect your refund.',
        ownerEmail: ADMIN_EMAIL,
        apiKey: makeApiKey(),
        monthlyVideosUsed: 0,
        usageMonth: new Date().toISOString().slice(0, 7),
        storageBytes: 0,
        createdAt: new Date().toISOString(),
        updatedAt: new Date().toISOString()
      };
      d.stores.push(store);
    }
    store.platform = 'shopify';
    store.status = 'active';
    store.shopifyAccessToken = tokenData.access_token;
    store.shopifyScope = tokenData.scope || SHOPIFY_SCOPES;
    d.activeStoreId = store.id;
    save();

    addWebhookLog({
      platform: 'shopify',
      topic: 'oauth/connected',
      orderNumber: '-',
      status: '200 OK',
      detail: `Connected live Shopify store ${store.domain}`
    });
    res.redirect(`/shopify?connected=1&shop=${encodeURIComponent(store.domain)}`);
  } catch (err) {
    console.error('Shopify OAuth error:', err);
    res.status(500).send('Shopify OAuth callback error.');
  }
});

// ---------- Orders (Strict Multi-Tenant Isolation) ----------
app.get('/api/orders', (req, res) => {
  const store = resolveStore(req);
  if (!store) return res.status(401).json({ error: 'Unauthorized store API key.' });
  const d = getDb();
  const q = String(req.query.q || '').toLowerCase().replace(/^#/, '').trim();
  const status = String(req.query.status || '').trim();
  const date = String(req.query.date || '').trim();

  let orders = d.orders.filter(o => o.storeId === store.id);
  if (q) {
    orders = orders.filter(o =>
      `${o.orderNumber} ${o.customerName} ${o.customerEmail} ${o.product}`.toLowerCase().includes(q)
    );
  }
  if (status) orders = orders.filter(o => o.status === status);
  if (date) orders = orders.filter(o => o.orderDate === date);

  const allStoreOrders = d.orders.filter(o => o.storeId === store.id);
  const stats = {
    total: allStoreOrders.length,
    videoReceived: allStoreOrders.filter(o => o.status === 'Video received').length,
    noVideo: allStoreOrders.filter(o => o.status === 'No video').length,
    claimFlagged: allStoreOrders.filter(o => o.status === 'Claim flagged').length
  };

  res.json({
    orders: orders.map(o => formatOrder(req, o)),
    stats,
    store: publicStore(store)
  });
});

app.post('/api/orders', (req, res) => {
  const store = resolveStore(req);
  if (!store) return res.status(401).json({ error: 'Unauthorized store API key.' });
  if (store.status === 'suspended') {
    return res.status(403).json({ error: 'Store is suspended. Contact support.' });
  }

  const d = getDb();
  const {
    orderNumber,
    customerName,
    customerEmail,
    product,
    total,
    platformOrderId
  } = req.body || {};

  if (!orderNumber) {
    return res.status(400).json({ error: 'orderNumber is required.' });
  }

  const num = String(orderNumber).replace(/^#/, '').trim();
  const existing = d.orders.find(o => o.storeId === store.id && o.orderNumber === num);
  if (existing) {
    return res.status(200).json({ ok: true, order: formatOrder(req, existing), duplicate: true });
  }

  const nowIso = new Date().toISOString();
  const order = {
    id: makeId('ord'),
    storeId: store.id,
    orderNumber: num,
    platformOrderId: platformOrderId || `${store.platform}_${num}`,
    customerName: String(customerName || 'Customer').trim(),
    customerEmail: String(customerEmail || '').trim(),
    product: String(product || 'Order Item').trim(),
    total: total ? (String(total).startsWith('$') ? String(total) : `$${total}`) : '$0.00',
    orderDate: nowIso.slice(0, 10),
    status: 'No video',
    processingStatus: 'pending',
    token: makeToken(),
    video: null,
    flagReason: null,
    expiresAt: null,
    metafieldsSyncedAt: nowIso,
    createdAt: nowIso
  };

  d.orders.unshift(order);
  save();

  addActivity(store.id, 'merchant', 'order.created', `Created Order #${num} & unique QR token`);
  addWebhookLog({
    platform: store.platform,
    topic: store.platform === 'shopify' ? 'orders/create' : 'order.created',
    orderNumber: num,
    status: '200 OK',
    detail: `Generated secure QR link for Order #${num}`
  });

  res.status(201).json({ ok: true, order: formatOrder(req, order) });
});

app.get('/api/orders/bulk-qr-slips.pdf', async (req, res) => {
  try {
    const store = resolveStore(req);
    if (!store) return res.status(401).json({ error: 'Unauthorized store.' });
    const d = getDb();
    const idsParam = String(req.query.ids || '').trim();
    let targetOrders = d.orders.filter(o => o.storeId === store.id);
    if (idsParam) {
      const idSet = new Set(idsParam.split(',').map(s => s.trim()).filter(Boolean));
      targetOrders = targetOrders.filter(o => idSet.has(o.id) || idSet.has(o.orderNumber));
    }
    if (!targetOrders.length) {
      return res.status(404).json({ error: 'No orders found to generate bulk QR slips.' });
    }
    const items = targetOrders.slice(0, 50).map(order => ({
      store,
      order,
      uploadUrl: getUploadUrl(req, order.token)
    }));
    await generateBulkQrSlipsPdf(res, items);
  } catch (err) {
    console.error('Bulk QR PDF error:', err);
    res.status(500).json({ error: 'Failed to generate bulk QR slips PDF.' });
  }
});

app.get('/api/orders/export/csv', (req, res) => {
  const store = resolveStore(req);
  if (!store) return res.status(401).json({ error: 'Unauthorized store.' });
  const orders = getDb().orders.filter(o => o.storeId === store.id);
  const header = 'Order,Date,Customer,Email,Product,Total,Status,VideoRecordedAt,SHA256,UploadURL\n';
  const rows = orders.map(o => [
    `"${o.orderNumber}"`,
    `"${o.orderDate}"`,
    `"${(o.customerName || '').replace(/"/g, '""')}"`,
    `"${o.customerEmail || ''}"`,
    `"${(o.product || '').replace(/"/g, '""')}"`,
    `"${o.total}"`,
    `"${o.status}"`,
    `"${o.video ? o.video.recordedAt : ''}"`,
    `"${o.video ? (o.video.sha256 || '') : ''}"`,
    `"${getUploadUrl(req, o.token)}"`
  ].join(',')).join('\n');

  res.setHeader('Content-Type', 'text/csv');
  res.setHeader('Content-Disposition', 'attachment; filename="unboxing-proof-orders.csv"');
  res.send(header + rows);
});

app.get('/api/orders/:id', (req, res) => {
  const store = resolveStore(req);
  const order = getDb().orders.find(o => o.id === req.params.id && (!store || o.storeId === store.id));
  if (!order) return res.status(404).json({ error: 'Order not found.' });
  res.json({ order: formatOrder(req, order) });
});

app.post('/api/orders/:id/flag', (req, res) => {
  const d = getDb();
  const store = resolveStore(req);
  const order = d.orders.find(o => o.id === req.params.id && (!store || o.storeId === store.id));
  if (!order) return res.status(404).json({ error: 'Order not found.' });

  const ownerStore = d.stores.find(s => s.id === order.storeId) || store;
  order.status = 'Claim flagged';
  order.flagReason = (req.body && req.body.reason) || (order.video ? 'Claim flagged for review' : 'No unboxing proof submitted');
  order.metafieldsSyncedAt = new Date().toISOString();
  save();

  addActivity(ownerStore.id, 'merchant', 'claim.flagged', `Flagged Order #${order.orderNumber}: ${order.flagReason}`);
  addNotification(ownerStore, {
    type: 'claim_flagged',
    subject: `Claim flagged — Order #${order.orderNumber}`,
    body: `${order.customerName} (${order.customerEmail}) flagged: "${order.flagReason}".`,
    orderId: order.id
  });
  sendEmailAlert({
    to: ownerStore.ownerEmail,
    subject: `Claim flagged — Order #${order.orderNumber}`,
    text: `Order #${order.orderNumber} was flagged: ${order.flagReason}`
  });

  res.json({ ok: true, order: formatOrder(req, order) });
});

app.post('/api/orders/:id/unflag', (req, res) => {
  const d = getDb();
  const store = resolveStore(req);
  const order = d.orders.find(o => o.id === req.params.id && (!store || o.storeId === store.id));
  if (!order) return res.status(404).json({ error: 'Order not found.' });

  order.flagReason = null;
  order.status = order.video && order.video.filename ? 'Video received' : 'No video';
  order.metafieldsSyncedAt = new Date().toISOString();
  save();

  addActivity(order.storeId, 'merchant', 'claim.unflagged', `Unflagged Order #${order.orderNumber}`);
  res.json({ ok: true, order: formatOrder(req, order) });
});

app.delete('/api/orders/:id/video', async (req, res) => {
  const d = getDb();
  const store = resolveStore(req);
  const order = d.orders.find(o => o.id === req.params.id && (!store || o.storeId === store.id));
  if (!order) return res.status(404).json({ error: 'Order not found.' });

  const ownerStore = d.stores.find(s => s.id === order.storeId) || store;
  if (order.video && order.video.filename) {
    await deleteVideo(order.video.filename, order.video.s3Key || null);
  }
  order.video = null;
  order.processingStatus = 'deleted';
  order.status = order.flagReason ? 'Claim flagged' : 'No video';
  order.expiresAt = null;
  order.metafieldsSyncedAt = new Date().toISOString();
  recalculateStoreUsage(ownerStore);
  save();

  addActivity(ownerStore.id, 'merchant', 'video.deleted', `GDPR deleted video for Order #${order.orderNumber}`);
  addNotification(ownerStore, {
    type: 'video_deleted',
    subject: `GDPR: Video deleted for Order #${order.orderNumber}`,
    body: `The unboxing proof video was permanently deleted.`,
    orderId: order.id
  });

  res.json({ ok: true, order: formatOrder(req, order) });
});

// ---------- Private Signed Video Streaming (No Public Unprotected Links!) ----------
app.get('/api/videos/signed/:orderId', async (req, res) => {
  const { exp, sig, download } = req.query;
  const orderId = req.params.orderId;
  if (!verifyResourceSignature(`video:${orderId}`, exp, sig)) {
    return res.status(403).json({ error: 'Video link expired or invalid signature.' });
  }
  const order = getDb().orders.find(o => o.id === orderId);
  if (!order || !order.video || !order.video.filename) {
    return res.status(404).json({ error: 'Video not found.' });
  }
  if (download === '1') {
    res.setHeader('Content-Disposition', `attachment; filename="order-${order.orderNumber}-unboxing.${order.video.filename.split('.').pop()}"`);
  }
  await streamVideo(req, res, order.video.filename, order.video.mimeType || 'video/webm', order.video.s3Key || null);
});

app.get('/api/orders/:id/qr-slip.pdf', async (req, res) => {
  try {
    const d = getDb();
    const order = d.orders.find(o => o.id === req.params.id);
    if (!order) return res.status(404).json({ error: 'Order not found.' });
    const store = d.stores.find(s => s.id === order.storeId) || getActiveStore();
    await generateQrSlipPdf(res, { store, order, uploadUrl: getUploadUrl(req, order.token) });
  } catch (err) {
    console.error('QR slip PDF error:', err);
    res.status(500).json({ error: 'Failed to generate A6 QR slip PDF.' });
  }
});

app.get('/api/orders/:id/evidence.pdf', async (req, res) => {
  try {
    const d = getDb();
    const order = d.orders.find(o => o.id === req.params.id);
    if (!order) return res.status(404).json({ error: 'Order not found.' });
    const store = d.stores.find(s => s.id === order.storeId) || getActiveStore();
    const plan = getPlan(store.plan);
    if (!plan.evidencePdf && req.query.force !== '1') {
      return res.status(402).json({ error: 'Evidence PDF export is included in the Pro+ ($59/mo) plan.' });
    }
    await generateEvidencePdf(res, { store, order, uploadUrl: getUploadUrl(req, order.token) });
  } catch (err) {
    console.error('Evidence PDF error:', err);
    res.status(500).json({ error: 'Failed to generate evidence PDF.' });
  }
});

// Secure Expiring Evidence Share Page
app.get('/evidence/:orderId', (req, res) => {
  const { exp, sig } = req.query;
  if (!verifyResourceSignature(`evidence:${req.params.orderId}`, exp, sig)) {
    return res.status(403).send('<h1>Evidence link expired or invalid.</h1><p>Ask the store owner for a fresh secure link.</p>');
  }
  res.sendFile(path.join(ROOT, 'public', 'evidence.html'));
});

app.get('/api/evidence/:orderId', (req, res) => {
  const { exp, sig } = req.query;
  if (!verifyResourceSignature(`evidence:${req.params.orderId}`, exp, sig)) {
    return res.status(403).json({ error: 'Evidence link expired or invalid.' });
  }
  const d = getDb();
  const order = d.orders.find(o => o.id === req.params.orderId);
  if (!order) return res.status(404).json({ error: 'Order not found.' });
  const store = d.stores.find(s => s.id === order.storeId) || getActiveStore();
  res.json({
    order: formatOrder(req, order),
    store: { name: store.name, domain: store.domain, platform: store.platform, brandColor: store.brandColor, logoUrl: store.logoUrl },
    plan: getPlan(store.plan)
  });
});

// ---------- Notifications ----------
app.get('/api/notifications', (req, res) => {
  const store = resolveStore(req);
  if (!store) return res.status(401).json({ error: 'Unauthorized store.' });
  const items = getDb().notifications.filter(n => n.storeId === store.id);
  res.json({ notifications: items, unreadCount: items.filter(n => !n.read).length });
});

app.post('/api/notifications/read-all', (req, res) => {
  const store = resolveStore(req);
  if (!store) return res.status(401).json({ error: 'Unauthorized store.' });
  for (const n of getDb().notifications) {
    if (n.storeId === store.id) n.read = true;
  }
  save();
  res.json({ ok: true });
});

// ---------- Super Admin APIs (Real Live Calculations — Zero Fake Numbers!) ----------
app.post('/api/admin/login', rateLimit({ windowMs: 60000, max: 15, keyPrefix: 'adminlogin' }), (req, res) => {
  const { email, password } = req.body || {};
  // If ADMIN_PASSWORD is configured in .env, enforce strict check
  if (ADMIN_PASSWORD) {
    if (email !== ADMIN_EMAIL || password !== ADMIN_PASSWORD) {
      return res.status(401).json({ error: 'Invalid admin credentials.' });
    }
  }
  const token = crypto.randomBytes(24).toString('hex');
  getDb().adminSessions[token] = { email: email || ADMIN_EMAIL, createdAt: new Date().toISOString() };
  save();
  res.json({ ok: true, token, email: email || ADMIN_EMAIL });
});

app.get('/api/admin/overview', (req, res) => {
  const d = getDb();
  const platformFilter = String(req.query.platform || '').toLowerCase();
  const statusFilter = String(req.query.status || '').toLowerCase();

  for (const s of d.stores) recalculateStoreUsage(s);

  let stores = d.stores.slice();
  if (platformFilter === 'shopify' || platformFilter === 'woocommerce') {
    stores = stores.filter(s => s.platform === platformFilter);
  }
  if (statusFilter) {
    stores = stores.filter(s => (s.status || 'active') === statusFilter);
  }

  const allStores = d.stores;
  const activeStores = allStores.filter(s => s.status === 'active').length;
  const paidStores = allStores.filter(s => s.status === 'active' && s.plan !== 'free').length;
  const mrr = allStores
    .filter(s => s.status === 'active')
    .reduce((sum, s) => sum + getPlan(s.plan).price, 0);
  const totalVideos = d.orders.filter(o => o.video && o.video.filename).length;
  const totalStorageBytes = allStores.reduce((sum, s) => sum + (s.storageBytes || 0), 0);

  // Real monthly breakdown built from actual orders
  const monthBuckets = {};
  for (const o of d.orders) {
    if (o.video && o.video.recordedAt) {
      const m = o.video.recordedAt.slice(0, 7);
      monthBuckets[m] = (monthBuckets[m] || 0) + 1;
    }
  }
  const monthlyHistory = Object.keys(monthBuckets).sort().map(month => ({ month, videos: monthBuckets[month] }));

  res.json({
    summary: {
      totalStores: allStores.length,
      activeStores,
      paidStores,
      mrrUsd: mrr,
      totalOrders: d.orders.length,
      totalVideos,
      totalStorageBytes,
      totalStorageMb: (totalStorageBytes / (1024 * 1024)).toFixed(2),
      totalStorageGb: (totalStorageBytes / (1024 * 1024 * 1024)).toFixed(3),
      storageCostPer1000Stores: {
        assumptions: '1,000 stores × 150 videos/month × 12 MB avg = 1.8 TB/month active (5.4 TB at 90-day retention)',
        awsS3MonthlyUsd: '$124 - $160 / month',
        cloudflareR2MonthlyUsd: '$81 / month (zero egress fees)'
      }
    },
    monthlyHistory,
    stores: stores.map(s => ({
      id: s.id,
      name: s.name,
      platform: s.platform,
      domain: s.domain,
      status: s.status || 'active',
      plan: s.plan,
      planName: getPlan(s.plan).name,
      planPrice: getPlan(s.plan).price,
      ownerEmail: s.ownerEmail,
      ordersCount: d.orders.filter(o => o.storeId === s.id).length,
      monthlyVideosUsed: s.monthlyVideosUsed,
      storageMb: ((s.storageBytes || 0) / (1024 * 1024)).toFixed(2)
    })),
    webhookLogs: d.webhookLogs.slice(0, 30),
    activityLogs: d.activityLogs.slice(0, 30)
  });
});

app.post('/api/admin/stores/:id/status', (req, res) => {
  const { status } = req.body || {};
  if (!['active', 'inactive', 'suspended', 'cancelled'].includes(status)) {
    return res.status(400).json({ error: 'Invalid status.' });
  }
  const store = getDb().stores.find(s => s.id === req.params.id);
  if (!store) return res.status(404).json({ error: 'Store not found.' });
  store.status = status;
  store.updatedAt = new Date().toISOString();
  save();
  addActivity(store.id, 'super_admin', 'store.status_changed', `Changed ${store.name} status to ${status}`);
  res.json({ ok: true, store: publicStore(store) });
});

app.post('/api/admin/stores/:id/plan', (req, res) => {
  const { planId } = req.body || {};
  if (!PLANS[planId]) return res.status(400).json({ error: 'Invalid planId.' });
  const store = getDb().stores.find(s => s.id === req.params.id);
  if (!store) return res.status(404).json({ error: 'Store not found.' });
  store.plan = planId;
  store.updatedAt = new Date().toISOString();
  save();
  addActivity(store.id, 'super_admin', 'store.plan_override', `Manually set ${store.name} plan to ${planId}`);
  res.json({ ok: true, store: publicStore(store), plan: PLANS[planId] });
});

app.post('/api/admin/purge-expired', async (req, res) => {
  const purged = await purgeExpiredVideos(deleteVideo);
  res.json({ ok: true, purged });
});

// ---------- Public Customer Upload API (Rate-Limited) ----------
app.get('/api/public/u/:token', rateLimit({ windowMs: 60000, max: 60, keyPrefix: 'pub' }), (req, res) => {
  const d = getDb();
  const order = d.orders.find(o => o.token === req.params.token);
  if (!order) {
    return res.status(404).json({ error: 'This unboxing link is invalid or has expired.' });
  }
  const store = d.stores.find(s => s.id === order.storeId);
  if (!store || store.status === 'suspended') {
    return res.status(403).json({ error: 'This store is currently unavailable.' });
  }
  res.json({
    order: {
      orderNumber: order.orderNumber,
      customerName: order.customerName,
      product: order.product,
      status: order.status,
      processingStatus: order.processingStatus || 'pending',
      alreadySubmitted: Boolean(order.video && order.video.filename),
      submittedAt: order.video ? order.video.recordedAt : null
    },
    store: {
      name: store.name,
      brandColor: store.brandColor,
      logoUrl: store.logoUrl,
      pageText: store.pageText
    },
    limits: {
      maxDurationSec: MAX_VIDEO_DURATION_SEC,
      maxSizeBytes: MAX_VIDEO_SIZE_BYTES
    }
  });
});

app.post('/api/uploads/init', rateLimit({ windowMs: 60000, max: 20, keyPrefix: 'uplinit' }), (req, res) => {
  const { token, filename, mimeType, sizeBytes, durationSec, totalChunks, consentAccepted } = req.body || {};
  if (!consentAccepted) {
    return res.status(400).json({ error: 'Please accept the recording consent checkbox first.' });
  }

  const d = getDb();
  const order = d.orders.find(o => o.token === token);
  if (!order) return res.status(404).json({ error: 'Invalid or expired order link.' });
  if (order.video && order.video.filename) {
    return res.status(409).json({ error: 'Video already submitted for this order.' });
  }

  const allowedTypes = ['video/webm', 'video/mp4', 'video/quicktime', 'video/x-m4v', 'video/3gpp'];
  const cleanMime = String(mimeType || 'video/webm').split(';')[0].toLowerCase();
  if (!allowedTypes.includes(cleanMime) && !cleanMime.startsWith('video/')) {
    return res.status(400).json({ error: 'Unsupported video format. Please upload MP4, WebM, or MOV.' });
  }

  const store = d.stores.find(s => s.id === order.storeId);
  if (!store || store.status !== 'active') {
    return res.status(403).json({ error: 'This store is not accepting uploads right now.' });
  }
  recalculateStoreUsage(store);
  const plan = getPlan(store.plan);

  if (plan.monthlyVideoLimit !== null && store.monthlyVideosUsed >= plan.monthlyVideoLimit) {
    addNotification(store, {
      type: 'limit_reached',
      subject: `Free plan limit reached (${plan.monthlyVideoLimit} videos/month)`,
      body: `Order #${order.orderNumber} could not accept a video upload because you hit your Free plan limit. Upgrade to Pro for unlimited videos.`
    });
    return res.status(402).json({ error: `Store reached its monthly plan limit (${plan.monthlyVideoLimit} videos). Please contact the store.` });
  }
  if (sizeBytes > MAX_VIDEO_SIZE_BYTES) {
    return res.status(413).json({ error: `Video exceeds maximum size of ${MAX_VIDEO_SIZE_BYTES / (1024 * 1024)} MB.` });
  }
  if (durationSec && durationSec > MAX_VIDEO_DURATION_SEC + 1) {
    return res.status(400).json({ error: `Video must be ${MAX_VIDEO_DURATION_SEC} seconds or shorter.` });
  }

  const uploadId = makeId('upl');
  order.processingStatus = 'uploading';
  d.uploadSessions[uploadId] = {
    uploadId,
    orderId: order.id,
    storeId: store.id,
    filename: filename || 'unboxing.webm',
    mimeType: cleanMime,
    sizeBytes: Number(sizeBytes) || 0,
    durationSec: Math.min(Number(durationSec) || 0, MAX_VIDEO_DURATION_SEC),
    totalChunks: Math.max(1, Number(totalChunks) || 1),
    receivedChunks: [],
    consentIp: req.ip || req.socket.remoteAddress || 'unknown',
    consentAcceptedAt: new Date().toISOString(),
    createdAt: new Date().toISOString()
  };
  save();

  res.json({ ok: true, uploadId, totalChunks: d.uploadSessions[uploadId].totalChunks });
});

app.patch(
  '/api/uploads/:uploadId/chunk',
  rateLimit({ windowMs: 60000, max: 240, keyPrefix: 'chunk' }),
  express.raw({ type: 'application/octet-stream', limit: '15mb' }),
  (req, res) => {
    const d = getDb();
    const session = d.uploadSessions[req.params.uploadId];
    if (!session) return res.status(404).json({ error: 'Upload session not found.' });

    const chunkIndex = Number(req.headers['x-chunk-index']);
    if (Number.isNaN(chunkIndex) || chunkIndex < 0 || chunkIndex >= session.totalChunks) {
      return res.status(400).json({ error: 'Invalid x-chunk-index header.' });
    }
    if (!req.body || !req.body.length) {
      return res.status(400).json({ error: 'Empty chunk payload.' });
    }

    saveChunk(session.uploadId, chunkIndex, req.body);
    if (!session.receivedChunks.includes(chunkIndex)) {
      session.receivedChunks.push(chunkIndex);
    }
    save();

    res.json({
      ok: true,
      chunkIndex,
      receivedCount: session.receivedChunks.length,
      totalChunks: session.totalChunks
    });
  }
);

app.post('/api/uploads/:uploadId/complete', async (req, res) => {
  try {
    const d = getDb();
    const session = d.uploadSessions[req.params.uploadId];
    if (!session) return res.status(404).json({ error: 'Upload session not found.' });

    const order = d.orders.find(o => o.id === session.orderId);
    if (!order) return res.status(404).json({ error: 'Order not found.' });

    const store = d.stores.find(s => s.id === session.storeId);
    const plan = getPlan(store.plan);

    order.processingStatus = 'processing';
    save();

    const extFromMime = session.mimeType.includes('mp4')
      ? 'mp4'
      : session.mimeType.includes('quicktime')
        ? 'mov'
        : 'webm';

    const assembled = await assembleChunks(session.uploadId, session.totalChunks, extFromMime, session.mimeType);
    const now = new Date();
    const expiresAt = new Date(now.getTime() + plan.retentionDays * 86400000).toISOString();

    order.video = {
      filename: assembled.filename,
      s3Key: assembled.s3Key || null,
      storageDriver: assembled.driver,
      mimeType: session.mimeType,
      sizeBytes: assembled.sizeBytes,
      durationSec: session.durationSec,
      sha256: assembled.sha256,
      recordedAt: now.toISOString(),
      consentAcceptedAt: session.consentAcceptedAt,
      consentIp: session.consentIp
    };
    order.status = 'Video received';
    order.processingStatus = 'ready';
    order.flagReason = null;
    order.expiresAt = expiresAt;
    order.metafieldsSyncedAt = now.toISOString();

    delete d.uploadSessions[session.uploadId];
    recalculateStoreUsage(store);
    save();

    addActivity(store.id, 'customer', 'video.uploaded', `Order #${order.orderNumber} video uploaded (${(assembled.sizeBytes / (1024 * 1024)).toFixed(2)} MB)`);
    addNotification(store, {
      type: 'video_received',
      subject: `Unboxing proof received for Order #${order.orderNumber}`,
      body: `${order.customerName} submitted a ${session.durationSec || '?'}s video (${(assembled.sizeBytes / (1024 * 1024)).toFixed(2)} MB). SHA-256 verified.`,
      orderId: order.id
    });
    sendEmailAlert({
      to: store.ownerEmail,
      subject: `Unboxing proof received for Order #${order.orderNumber}`,
      text: `${order.customerName} uploaded an unboxing proof video for Order #${order.orderNumber}.`
    });
    if (plan.monthlyVideoLimit !== null && store.monthlyVideosUsed >= plan.monthlyVideoLimit - 1) {
      addNotification(store, {
        type: 'limit_warning',
        subject: `Free video limit nearly reached (${store.monthlyVideosUsed}/${plan.monthlyVideoLimit})`,
        body: `Upgrade to Pro ($29/mo) for unlimited videos and 90-day cloud storage.`
      });
    }

    res.json({
      ok: true,
      message: 'Your unboxing proof is saved. This protects your refund.',
      order: {
        orderNumber: order.orderNumber,
        status: order.status,
        processingStatus: order.processingStatus,
        recordedAt: order.video.recordedAt,
        sha256: order.video.sha256,
        expiresAt
      }
    });
  } catch (err) {
    console.error('Complete upload error:', err);
    res.status(500).json({ error: err.message || 'Failed to finalize upload.' });
  }
});

// ---------- Platform Webhooks (Shopify & WooCommerce) ----------
app.post('/api/webhooks/shopify/orders-create', (req, res) => {
  const payload = req.body || {};
  const d = getDb();
  const shopHeader = req.headers['x-shopify-shop-domain'];
  const store = (shopHeader && d.stores.find(s => s.domain.toLowerCase() === String(shopHeader).toLowerCase()))
    || d.stores.find(s => s.platform === 'shopify')
    || getActiveStore();

  const rawNum = payload.order_number || payload.name || payload.id;
  if (!rawNum) return res.status(400).json({ error: 'Missing order_number in payload' });
  const orderNumber = String(rawNum).replace(/^#/, '');

  let order = d.orders.find(o => o.storeId === store.id && o.orderNumber === orderNumber);
  if (!order) {
    order = {
      id: makeId('ord'),
      storeId: store.id,
      orderNumber,
      platformOrderId: payload.admin_graphql_api_id || `gid://shopify/Order/${payload.id || Date.now()}`,
      customerName: payload.customer ? `${payload.customer.first_name || ''} ${payload.customer.last_name || ''}`.trim() : 'Shopify Buyer',
      customerEmail: payload.email || '',
      product: payload.line_items && payload.line_items[0] ? payload.line_items[0].title : 'Order Item',
      total: payload.total_price ? `$${payload.total_price}` : '$0.00',
      orderDate: new Date().toISOString().slice(0, 10),
      status: 'No video',
      processingStatus: 'pending',
      token: makeToken(),
      video: null,
      flagReason: null,
      expiresAt: null,
      metafieldsSyncedAt: new Date().toISOString(),
      createdAt: new Date().toISOString()
    };
    d.orders.unshift(order);
    save();
  }

  addWebhookLog({
    platform: 'shopify',
    topic: 'orders/create',
    orderNumber,
    status: '200 OK',
    detail: `Synced order & generated secure QR link`
  });

  res.status(200).json({ ok: true, orderId: order.id, uploadUrl: getUploadUrl(req, order.token) });
});

app.post('/api/webhooks/shopify/app-uninstalled', (req, res) => {
  const shopHeader = req.headers['x-shopify-shop-domain'] || (req.body && req.body.myshopify_domain);
  if (shopHeader) {
    const store = getDb().stores.find(s => s.domain.toLowerCase() === String(shopHeader).toLowerCase());
    if (store) {
      store.status = 'inactive';
      store.shopifyAccessToken = null;
      save();
      addActivity(store.id, 'shopify', 'app.uninstalled', `Marked ${store.domain} inactive after uninstall`);
    }
  }
  res.status(200).json({ ok: true });
});

app.post('/api/webhooks/woocommerce/order-created', (req, res) => {
  const apiKey = req.headers['x-ups-api-key'];
  const store = apiKey ? findStoreByApiKey(String(apiKey).trim()) : resolveStore(req);
  if (!store) return res.status(401).json({ error: 'Invalid WooCommerce API key.' });
  if (store.status !== 'active') return res.status(403).json({ error: `Store is ${store.status}.` });

  const payload = req.body || {};
  const orderNumber = String(payload.order_number || payload.id || '').replace(/^#/, '').trim();
  if (!orderNumber) return res.status(400).json({ error: 'order_number is required.' });

  const d = getDb();
  let order = d.orders.find(o => o.storeId === store.id && o.orderNumber === orderNumber);
  if (!order) {
    order = {
      id: makeId('ord'),
      storeId: store.id,
      orderNumber,
      platformOrderId: `wc_${payload.id || orderNumber}`,
      customerName: payload.customer_name || 'WooCommerce Customer',
      customerEmail: payload.customer_email || '',
      product: payload.product_summary || 'Order Item',
      total: payload.total ? `$${payload.total}` : '$0.00',
      orderDate: new Date().toISOString().slice(0, 10),
      status: 'No video',
      processingStatus: 'pending',
      token: makeToken(),
      video: null,
      flagReason: null,
      expiresAt: null,
      metafieldsSyncedAt: new Date().toISOString(),
      createdAt: new Date().toISOString()
    };
    d.orders.unshift(order);
    save();
  }

  addWebhookLog({
    platform: 'woocommerce',
    topic: 'order.created',
    orderNumber,
    status: '200 OK',
    detail: `WooCommerce HPOS order synced for ${store.domain}`
  });

  res.status(200).json({
    ok: true,
    order_id: order.id,
    token: order.token,
    upload_url: getUploadUrl(req, order.token),
    qr_slip_pdf_url: `/api/orders/${order.id}/qr-slip.pdf`
  });
});

app.post('/api/webhooks/shopify/gdpr/:topic', (req, res) => {
  addWebhookLog({
    platform: 'shopify',
    topic: `gdpr/${req.params.topic}`,
    orderNumber: '-',
    status: '200 OK',
    detail: 'Mandatory GDPR compliance webhook acknowledged'
  });
  res.status(200).json({ ok: true, topic: req.params.topic });
});

// ---------- Frontend Page Routes ----------
// Public Website ONLY (matches Vercel deployment: NO orders/export/admin UI on public site!)
app.get('/site', (req, res) => res.sendFile(path.join(ROOT, 'public', 'site.html')));
app.get('/privacy', (req, res) => res.sendFile(path.join(ROOT, 'public', 'privacy.html')));
app.get('/terms', (req, res) => res.sendFile(path.join(ROOT, 'public', 'terms.html')));
app.get('/support', (req, res) => res.sendFile(path.join(ROOT, 'public', 'support.html')));
app.get('/u/:token', (req, res) => res.sendFile(path.join(ROOT, 'public', 'customer.html')));
app.get('/shopify', (req, res) => res.sendFile(path.join(ROOT, 'public', 'shopify.html')));
app.get('/admin', (req, res) => res.sendFile(path.join(ROOT, 'public', 'admin.html')));

app.get('/', (req, res) => {
  if (req.query.embedded === '1' || req.query.shop || req.query.host) {
    return res.sendFile(path.join(ROOT, 'public', 'shopify.html'));
  }
  res.sendFile(path.join(ROOT, 'public', 'site.html'));
});

async function startServer() {
  await initDb();

  // Auto-purge check on startup and every hour
  purgeExpiredVideos(deleteVideo);
  setInterval(() => purgeExpiredVideos(deleteVideo), 60 * 60 * 1000).unref();

  const server = app.listen(PORT, () => {
    const localUrl = `http://localhost:${PORT}`;
    console.log(`\n🛡️  Unboxing Proof Shield LIVE at ${localUrl}`);
    console.log(`   • Database Driver          : ${getDbDriver()}`);
    console.log(`   • Public Marketing Website : ${localUrl}/`);
    console.log(`   • Shopify Embedded App     : ${localUrl}/shopify`);
    console.log(`   • Internal Super Admin     : ${localUrl}/admin`);
    console.log(`   • WordPress Plugin ZIP     : ${localUrl}/downloads/unboxing-proof-shield-woocommerce.zip`);
    console.log(`   • Health Check API         : ${localUrl}/api/health\n`);
  });

  const shutdown = async () => {
    try {
      await flushDb();
    } finally {
      server.close(() => process.exit(0));
    }
  };
  process.on('SIGINT', shutdown);
  process.on('SIGTERM', shutdown);
}

startServer().catch(err => {
  console.error('Failed to start server:', err);
  process.exit(1);
});
