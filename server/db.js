const fs = require('fs');
const crypto = require('crypto');
const { DB_FILE, PLANS } = require('./config');

function makeToken() {
  return crypto.randomBytes(20).toString('base64url');
}

function makeApiKey() {
  return `ups_live_${crypto.randomBytes(18).toString('hex')}`;
}

function makeId(prefix = 'id') {
  return `${prefix}_${crypto.randomBytes(6).toString('hex')}`;
}

/**
 * Clean, zero-demo production database schema.
 * Stores, orders, videos, customers, activityLogs, notifications, webhookLogs
 * are all real database records — NO fake inflated metrics or sample videos.
 */
function buildInitialData() {
  const defaultStoreId = 'store_primary';
  const nowIso = new Date().toISOString();

  return {
    activeStoreId: defaultStoreId,
    users: [
      {
        id: 'usr_owner',
        email: process.env.ADMIN_EMAIL || 'admin@unboxingproofshield.com',
        role: 'super_admin',
        createdAt: nowIso
      }
    ],
    stores: [
      {
        id: defaultStoreId,
        name: 'Unboxing Proof Shield Store',
        platform: 'shopify',
        domain: 'test-sofa-site.myshopify.com',
        status: 'active', // active | inactive | suspended | cancelled
        plan: 'free',
        brandColor: '#0b6b53',
        logoUrl: '',
        slipText: 'Scan before you open. Record your unboxing to protect your refund.',
        pageText: 'Record your unboxing to protect your refund.',
        ownerEmail: process.env.ADMIN_EMAIL || 'admin@unboxingproofshield.com',
        apiKey: makeApiKey(),
        monthlyVideosUsed: 0,
        usageMonth: nowIso.slice(0, 7),
        storageBytes: 0,
        createdAt: nowIso,
        updatedAt: nowIso
      }
    ],
    orders: [],
    notifications: [],
    webhookLogs: [],
    activityLogs: [
      {
        id: makeId('act'),
        storeId: defaultStoreId,
        actor: 'system',
        action: 'database.initialized',
        detail: 'Clean production database initialized (zero demo data).',
        createdAt: nowIso
      }
    ],
    uploadSessions: {},
    adminSessions: {}
  };
}

let db = null;
let mongoClient = null;
let mongoDb = null;
let dbDriver = 'local';
let flushTimer = null;
let flushInFlight = Promise.resolve();
let dirty = false;

function isMongoConfigured() {
  return Boolean(process.env.MONGODB_URI && process.env.MONGODB_URI.trim());
}

function getDbDriver() {
  return dbDriver;
}

function migrateIfNeeded(data) {
  if (!Array.isArray(data.users)) data.users = [];
  if (!Array.isArray(data.stores)) data.stores = [];
  if (!Array.isArray(data.orders)) data.orders = [];
  if (!Array.isArray(data.notifications)) data.notifications = [];
  if (!Array.isArray(data.webhookLogs)) data.webhookLogs = [];
  if (!Array.isArray(data.activityLogs)) data.activityLogs = [];
  if (!data.uploadSessions || typeof data.uploadSessions !== 'object') data.uploadSessions = {};
  if (!data.adminSessions || typeof data.adminSessions !== 'object') data.adminSessions = {};

  const currentMonth = new Date().toISOString().slice(0, 7);
  for (const s of data.stores) {
    if (!s.status) s.status = 'active';
    if (!s.apiKey) s.apiKey = makeApiKey();
    if (!s.usageMonth) s.usageMonth = currentMonth;
    if (s.usageMonth !== currentMonth) {
      s.usageMonth = currentMonth;
      s.monthlyVideosUsed = 0;
    }
    if (typeof s.storageBytes !== 'number') s.storageBytes = 0;
    if (typeof s.monthlyVideosUsed !== 'number') s.monthlyVideosUsed = 0;
  }
  return data;
}

function loadLocal() {
  if (fs.existsSync(DB_FILE)) {
    try {
      return migrateIfNeeded(JSON.parse(fs.readFileSync(DB_FILE, 'utf8')));
    } catch {
      return buildInitialData();
    }
  }
  return buildInitialData();
}

function saveLocal() {
  const tmp = DB_FILE + '.tmp';
  fs.writeFileSync(tmp, JSON.stringify(db, null, 2), 'utf8');
  fs.renameSync(tmp, DB_FILE);
}

/**
 * Persists the current in-memory state into MongoDB Atlas across clean collections
 * (avoids the 16 MB single-document limit as orders and stores grow).
 */
async function writeSnapshotToMongo() {
  if (!mongoDb || !db) return;

  const snap = JSON.parse(JSON.stringify(db));

  // 1. Metadata & session maps
  await mongoDb.collection('meta').updateOne(
    { _id: 'app_meta' },
    {
      $set: {
        activeStoreId: snap.activeStoreId || 'store_primary',
        users: snap.users || [],
        uploadSessions: snap.uploadSessions || {},
        adminSessions: snap.adminSessions || {},
        updatedAt: new Date().toISOString()
      }
    },
    { upsert: true }
  );

  // 2. Stores (upsert each by id)
  if (Array.isArray(snap.stores) && snap.stores.length > 0) {
    const ops = snap.stores.map(s => ({
      replaceOne: {
        filter: { _id: s.id },
        replacement: { _id: s.id, ...s },
        upsert: true
      }
    }));
    await mongoDb.collection('stores').bulkWrite(ops, { ordered: false });
  }

  // 3. Orders (upsert each by id; keep separate collection for scale)
  if (Array.isArray(snap.orders) && snap.orders.length > 0) {
    const ops = snap.orders.map(o => ({
      replaceOne: {
        filter: { _id: o.id },
        replacement: { _id: o.id, ...o },
        upsert: true
      }
    }));
    await mongoDb.collection('orders').bulkWrite(ops, { ordered: false });
  }

  // 4. Capped logs & notifications (sync exact list cleanly)
  const syncCappedCollection = async (name, items) => {
    const col = mongoDb.collection(name);
    const keepIds = items.map(item => item.id).filter(Boolean);
    if (items.length > 0) {
      const ops = items.map(item => ({
        replaceOne: {
          filter: { _id: item.id },
          replacement: { _id: item.id, ...item },
          upsert: true
        }
      }));
      await col.bulkWrite(ops, { ordered: false });
    }
    if (keepIds.length > 0) {
      await col.deleteMany({ _id: { $nin: keepIds } });
    } else {
      await col.deleteMany({});
    }
  };

  await Promise.all([
    syncCappedCollection('notifications', snap.notifications || []),
    syncCappedCollection('webhook_logs', snap.webhookLogs || []),
    syncCappedCollection('activity_logs', snap.activityLogs || [])
  ]);
}

function flushDb() {
  if (flushTimer) {
    clearTimeout(flushTimer);
    flushTimer = null;
  }
  if (!mongoDb || !dirty) {
    return flushInFlight;
  }
  dirty = false;
  flushInFlight = flushInFlight
    .then(() => writeSnapshotToMongo())
    .catch(err => {
      dirty = true;
      console.error('MongoDB flush error:', err.message);
    });
  return flushInFlight;
}

function scheduleMongoFlush() {
  dirty = true;
  if (flushTimer) return;
  flushTimer = setTimeout(() => {
    flushTimer = null;
    flushDb();
  }, 150);
  if (typeof flushTimer.unref === 'function') flushTimer.unref();
}

function stripMongoId(doc) {
  if (!doc) return doc;
  const { _id, ...rest } = doc;
  return rest;
}

/**
 * Initializes MongoDB Atlas if MONGODB_URI is configured, otherwise uses local db.json.
 * Always safe: if MongoDB cannot connect, falls back to local db.json instead of crashing.
 */
async function initDb() {
  if (!isMongoConfigured()) {
    db = loadLocal();
    saveLocal();
    dbDriver = 'local';
    return db;
  }

  try {
    const { MongoClient } = require('mongodb');
    const uri = process.env.MONGODB_URI.trim();
    const dbName = (process.env.MONGODB_DB_NAME || 'unboxing_proof_shield').trim();

    mongoClient = new MongoClient(uri, {
      serverSelectionTimeoutMS: 8000,
      maxPoolSize: 5
    });
    await mongoClient.connect();
    mongoDb = mongoClient.db(dbName);
    await mongoDb.command({ ping: 1 });

    const meta = await mongoDb.collection('meta').findOne({ _id: 'app_meta' });
    if (meta) {
      const [stores, orders, notifications, webhookLogs, activityLogs] = await Promise.all([
        mongoDb.collection('stores').find({}).toArray(),
        mongoDb.collection('orders').find({}).sort({ createdAt: -1 }).toArray(),
        mongoDb.collection('notifications').find({}).sort({ createdAt: -1 }).limit(200).toArray(),
        mongoDb.collection('webhook_logs').find({}).sort({ createdAt: -1 }).limit(150).toArray(),
        mongoDb.collection('activity_logs').find({}).sort({ createdAt: -1 }).limit(300).toArray()
      ]);

      db = migrateIfNeeded({
        activeStoreId: meta.activeStoreId || 'store_primary',
        users: Array.isArray(meta.users) ? meta.users : [],
        stores: stores.map(stripMongoId),
        orders: orders.map(stripMongoId),
        notifications: notifications.map(stripMongoId),
        webhookLogs: webhookLogs.map(stripMongoId),
        activityLogs: activityLogs.map(stripMongoId),
        uploadSessions: meta.uploadSessions || {},
        adminSessions: meta.adminSessions || {}
      });
    } else {
      // First run on MongoDB: seed from local db.json if it exists, else clean initial schema.
      db = loadLocal();
      await writeSnapshotToMongo();
    }

    dbDriver = 'mongodb';
    console.log(`🗄️  Connected to MongoDB Atlas database "${dbName}"`);
    return db;
  } catch (err) {
    console.error('MongoDB connection failed, falling back to local db.json:', err.message);
    if (mongoClient) {
      try {
        await mongoClient.close();
      } catch {
        // Ignore close errors.
      }
      mongoClient = null;
    }
    mongoDb = null;
    db = loadLocal();
    saveLocal();
    dbDriver = 'local';
    return db;
  }
}

function save() {
  if (!db) db = loadLocal();
  if (dbDriver === 'mongodb' && mongoDb) {
    scheduleMongoFlush();
    return;
  }
  saveLocal();
}

function getDb() {
  if (!db) {
    db = loadLocal();
    saveLocal();
  }
  return db;
}

function getActiveStore(reqStoreId = null) {
  const d = getDb();
  if (reqStoreId) {
    return d.stores.find(s => s.id === reqStoreId) || null;
  }
  return d.stores.find(s => s.id === d.activeStoreId) || d.stores[0];
}

function findStoreByApiKey(apiKey) {
  if (!apiKey) return null;
  return getDb().stores.find(s => s.apiKey === apiKey) || null;
}

function getPlan(planId) {
  return PLANS[planId] || PLANS.free;
}

function recalculateStoreUsage(store) {
  const d = getDb();
  const currentMonth = new Date().toISOString().slice(0, 7);
  const storeOrders = d.orders.filter(o => o.storeId === store.id);
  let bytes = 0;
  let monthVideos = 0;
  for (const o of storeOrders) {
    if (o.video && o.video.filename) {
      bytes += Number(o.video.sizeBytes) || 0;
      if ((o.video.recordedAt || '').slice(0, 7) === currentMonth) {
        monthVideos++;
      }
    }
  }
  store.storageBytes = bytes;
  store.monthlyVideosUsed = monthVideos;
  store.usageMonth = currentMonth;
}

function addNotification(store, { type, subject, body, orderId }) {
  const d = getDb();
  const entry = {
    id: makeId('ntf'),
    storeId: store.id,
    type,
    subject,
    body,
    orderId: orderId || null,
    to: store.ownerEmail,
    read: false,
    createdAt: new Date().toISOString()
  };
  d.notifications.unshift(entry);
  if (d.notifications.length > 200) d.notifications.length = 200;
  save();
  return entry;
}

function addActivity(storeId, actor, action, detail) {
  const d = getDb();
  const entry = {
    id: makeId('act'),
    storeId: storeId || null,
    actor: actor || 'system',
    action,
    detail,
    createdAt: new Date().toISOString()
  };
  d.activityLogs.unshift(entry);
  if (d.activityLogs.length > 300) d.activityLogs.length = 300;
  save();
  return entry;
}

function addWebhookLog({ platform, topic, orderNumber, status = '200 OK', detail }) {
  const d = getDb();
  const entry = {
    id: makeId('wh'),
    platform,
    topic,
    orderNumber: orderNumber || '-',
    status,
    detail,
    createdAt: new Date().toISOString()
  };
  d.webhookLogs.unshift(entry);
  if (d.webhookLogs.length > 150) d.webhookLogs.length = 150;
  save();
  return entry;
}

function purgeExpiredVideos(deleteVideoFn) {
  const d = getDb();
  const now = Date.now();
  let purged = 0;
  for (const order of d.orders) {
    if (order.video && order.expiresAt && new Date(order.expiresAt).getTime() < now) {
      if (deleteVideoFn && order.video.filename) {
        Promise.resolve(deleteVideoFn(order.video.filename, order.video.s3Key || null)).catch(err => {
          console.error('Purge delete error:', err.message);
        });
      }
      const store = d.stores.find(s => s.id === order.storeId);
      if (store) {
        addNotification(store, {
          type: 'video_expired',
          subject: `Retention Expired: Video deleted for Order #${order.orderNumber}`,
          body: `The unboxing video reached its retention limit and was automatically deleted.`,
          orderId: order.id
        });
      }
      order.video = null;
      order.processingStatus = 'deleted';
      order.status = order.flagReason ? 'Claim flagged' : 'No video';
      order.expiresAt = null;
      purged++;
    }
  }
  for (const s of d.stores) recalculateStoreUsage(s);
  if (purged > 0) save();
  return purged;
}

module.exports = {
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
};
