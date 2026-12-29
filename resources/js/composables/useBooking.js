// composables/useBooking.js
import { ref, reactive, computed, watch } from 'vue';

const STORAGE_KEYS = {
  selectedPackage: 'booking_selectedPackage',
  selectedTable: 'booking_selectedTable',
  selectedTableId: 'booking_selectedTableId',
  selectedTableCategory: 'booking_selectedTableCategory',
  form: 'booking_form',
};

const START_TIME_KEY = 'booking_start_time';
const END_TIME_KEY = 'booking_end_time';
const BOOKING_ID_KEY = 'booking_current_id';

const packages = ref({});
const tables = ref([]);
const bookingList = ref([]);
const start_time = ref(null);
const end_time = ref(null);
const name = ref(null);
const phone = ref(null);
const currentBookingId = ref(null);

name.value = sessionStorage.getItem('customer_name') || null;
phone.value = sessionStorage.getItem('customer_phone') || null;

start_time.value = sessionStorage.getItem(START_TIME_KEY) || null;
end_time.value = sessionStorage.getItem(END_TIME_KEY) || null;
currentBookingId.value = sessionStorage.getItem(BOOKING_ID_KEY) || null;

watch(start_time, (val) => {
  if (val) {
    sessionStorage.setItem(START_TIME_KEY, val);
  } else {
    sessionStorage.removeItem(START_TIME_KEY);
  }
});

watch(end_time, (val) => {
  if (val) {
    sessionStorage.setItem(END_TIME_KEY, val);
  } else {
    sessionStorage.removeItem(END_TIME_KEY);
  }
});

watch(name, (val) => {
  if (val) {
    sessionStorage.setItem('customer_name', val);
  } else {
    sessionStorage.removeItem('customer_name');
  }
});
watch(phone, (val) => {
  if (val) {
    sessionStorage.setItem('customer_phone', val);
  } else {
    sessionStorage.removeItem('customer_phone');
  }
});

watch(currentBookingId, (val) => {
  if (val) {
    sessionStorage.setItem(BOOKING_ID_KEY, val);
  } else {
    sessionStorage.removeItem(BOOKING_ID_KEY);
  }
});

// Khôi phục từ sessionStorage hoặc mặc định ban đầu
const selectedPackage = ref(
  JSON.parse(sessionStorage.getItem(STORAGE_KEYS.selectedPackage)) || null
);

const selectedTable = ref(
  JSON.parse(sessionStorage.getItem(STORAGE_KEYS.selectedTable)) || null
);

const selectedTableId = ref(
  JSON.parse(sessionStorage.getItem(STORAGE_KEYS.selectedTableId)) || null
);

const selectedTableCategory = ref(
  JSON.parse(sessionStorage.getItem(STORAGE_KEYS.selectedTableCategory)) || null
);

const form = reactive(
  JSON.parse(sessionStorage.getItem(STORAGE_KEYS.form)) || {}
);

const services = reactive({});

const param = new URLSearchParams(window.location.search);

// Đảm bảo form có key mảng khi thay đổi services
watch(
  () => Object.keys(services),
  (keys) => {
    keys.forEach((k) => {
      if (!Array.isArray(form[k])) form[k] = [];
    });
  },
  { immediate: true }
);

// Đồng bộ thay đổi selectedPackage vào sessionStorage
watch(
  selectedPackage,
  (val) => {
    sessionStorage.setItem(STORAGE_KEYS.selectedPackage, JSON.stringify(val));
  },
  { deep: true }
);

// Đồng bộ thay đổi selectedTable vào sessionStorage
watch(
  selectedTable,
  (val) => {
    sessionStorage.setItem(STORAGE_KEYS.selectedTable, JSON.stringify(val));
  },
  { deep: true }
);

// Đồng bộ thay đổi selectedTableId vào sessionStorage
watch(
  selectedTableId,
  (val) => {
    sessionStorage.setItem(STORAGE_KEYS.selectedTableId, JSON.stringify(val));
  }
);

watch(
  selectedTableCategory,
  (val) => {
    sessionStorage.setItem(STORAGE_KEYS.selectedTableCategory, JSON.stringify(val));
  }
);

// Đồng bộ thay đổi form (extras) vào sessionStorage
watch(
  form,
  (val) => {
    sessionStorage.setItem(STORAGE_KEYS.form, JSON.stringify(val));
    currentBookingId.value = null;
  },
  { deep: true }
);

watch([selectedPackage, selectedTable, selectedTableId, start_time, end_time], () => {
  currentBookingId.value = null;
}, { deep: true });

const formatVND = (v) =>
  (v || 0).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.') + ' đ';

function selectPackage(p) {
  selectedPackage.value = p;
}

function selectTable(t) {
  selectedTable.value = t.code;
  selectedTableCategory.value = t.category || null;
}

function selectId(t) {
  selectedTableId.value = t.id;
}

const excludeFreeCategories = ['desserts', 'services', 'office_services', 'other_services'];

function recalculateFree() {
  const freeOrigin = Number(sessionStorage.getItem('freeDrinks')) || 0;
  let freeLeft = freeOrigin;

  const allSelected = Object.entries(form).flatMap(([cate, list]) =>
    list.map((e) => ({ ...e, cate }))
  ).sort((a, b) => (a.selectedAt || 0) - (b.selectedAt || 0));

  for (const it of allSelected) {
    const list = form[it.cate];
    const idx = list.findIndex((x) => x.id === it.id);
    if (idx === -1) continue;

    // Nếu thuộc nhóm exclude thì bỏ qua free
    if (excludeFreeCategories.includes(it.cate)) {
      list[idx].freeApplied = 0;
      list[idx].totalPrice = it.quantity * it.price;
      continue;
    }

    // Nếu là category được áp free
    const freeForThis = Math.min(it.quantity, freeLeft);
    const payableQty = it.quantity - freeForThis;

    list[idx].freeApplied = freeForThis;
    list[idx].totalPrice = payableQty * it.price;
    if (!list[idx].selectedAt) list[idx].selectedAt = Date.now() + Math.random();

    freeLeft -= freeForThis;
  }
}

function toggleExtra(extra, category) {
  const list = form[category];
  const idx = list.findIndex((e) => e.id === extra.id);
  if (idx === -1) {
    list.push({
      ...extra,
      quantity: 1,
      selectedAt: Date.now() + Math.random(),
    });
  } else {
    list.splice(idx, 1);
  }
  recalculateFree();
}

function updateQuantity(category, id, value) {
  const list = form[category];
  const item = list.find((e) => e.id === id);
  if (item) {
    item.quantity = Math.max(1, Number(value) || 1);
  }
  recalculateFree();
}

const extras = computed(() => {
  const list = [];
  for (const key in form) {
    if (Array.isArray(form[key])) {
      list.push(...form[key]);
    }
  }
  return list;
});

const usesExtraOnlyPricing = computed(() => false);

function extraLinePrice(e) {
  // If recalculateFree has computed totalPrice (accounts for free drink allowance), use it
  if (typeof e.totalPrice !== 'undefined') {
    return Number(e.totalPrice) || 0;
  }
  return Number(e.price || 0) * (e.quantity || 1);
}

const floor2CustomPrice = ref(0);
const selectedFloor = ref(1);
const floor2BookingMode = ref('seat');
const floor2SeatCount = ref(1);
const floor2SeatsSelected = ref([]); // e.g. ['01', '02']

const total = computed(() => {
  // ── FLOOR 2 ──────────────────────────────────────────────────────────────
  // No package, no free drinks. Charge: seat/room price + all drinks at full price.
  if (selectedFloor.value === 2) {
    let s = floor2CustomPrice.value;
    extras.value.forEach((e) => {
      s += Number(e.price || 0) * (e.quantity || 1);
    });
    return s;
  }

  // ── FLOOR 1 ──────────────────────────────────────────────────────────────
  // Package price + drinks priced separately according to menu (minus any free_drinks_count if > 0).
  let s = 0;
  if (selectedPackage.value) {
    s += Number(selectedPackage.value.price) || 0;
  }
  extras.value.forEach((e) => {
    s += extraLinePrice(e);
  });
  return s;
});

const endTime = computed(() => {
  if (end_time.value) {
    const d = new Date(end_time.value);
    return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  }
  if (!selectedPackage.value) return '-';
  const d = new Date();
  d.setMinutes(d.getMinutes() + selectedPackage.value.duration);
  return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
});

function resetAll() {
  selectedPackage.value = null;
  selectedTable.value = null;
  selectedTableId.value = null;
  selectedTableCategory.value = null;
  Object.keys(form).forEach((key) => {
    if (Array.isArray(form[key])) {
      form[key] = [];
    }
  });
  start_time.value = null;
  end_time.value = null;
  name.value = null;
  phone.value = null;
  param.delete('id');
  param.delete('table');
  // Xoá sessionStorage khi reset
  sessionStorage.removeItem(STORAGE_KEYS.selectedPackage);
  sessionStorage.removeItem(STORAGE_KEYS.selectedTable);
  sessionStorage.removeItem(STORAGE_KEYS.selectedTableId);
  sessionStorage.removeItem(STORAGE_KEYS.selectedTableCategory);
  sessionStorage.removeItem(STORAGE_KEYS.form);
  sessionStorage.removeItem(START_TIME_KEY);
  sessionStorage.removeItem(END_TIME_KEY);
  sessionStorage.removeItem('customer_name');
  sessionStorage.removeItem('customer_phone');
  sessionStorage.removeItem('freeDrinks');
  sessionStorage.removeItem(BOOKING_ID_KEY);
  currentBookingId.value = null;

  fetchPackages();
  fetchTables();
  fetchServices();
}

function formatCategoryName(key) {
  switch (key) {
    case 'coffee':
      return 'CÀ PHÊ';
    case 'juice_tea':
      return 'TRÀ HOA QUẢ';
    case 'coffee_machine_arabica':
      return 'CÀ PHÊ MÁY ARABICA';
    case 'coffee_machine_special':
      return 'CÀ PHÊ MÁY ĐẶC BIỆT';
    case 'juice':
      return 'NƯỚC ÉP';
    case 'matcha':
      return 'MATCHA';
    case 'desserts':
      return 'MÓN TRÁNG MIỆNG';
    case 'meeting_room':
      return 'PHÒNG HỌP';
    case 'vip_room':
      return 'PHÒNG VIP';
    case 'indoor':
      return 'BÀN TRONG NHÀ';
    case 'outdoor':
      return 'BÀN NGOÀI TRỜI';
    case 'private':
      return 'CHỖ NGỒI RIÊNG TƯ';
    case 'basic':
      return 'GÓI CƠ BẢN';
    case 'vip':
      return 'ĐẶT PHÒNG HỌP';
    case 'ultra':
      return 'GÓI ULTRA';
    case 'services':
      return 'DỊCH VỤ';
    case 'office_services':
      return 'DỊCH VỤ VĂN PHÒNG';
    case 'other_services':
      return 'DICH VỤ KHÁC';
    case 'open_area':
      return 'KHU MỞ';
    default:
      return 'DICH VỤ KHÁC';
  }
}

async function fetchServices() {
  try {
    const res = await fetch('/api/extras');
    if (!res.ok) throw new Error('Failed to fetch services');
    const data = await res.json();
    Object.keys(services).forEach((k) => delete services[k]);
    Object.entries(data).forEach(([key, value]) => {
      services[key] = value || [];
      if (!Array.isArray(form[key])) form[key] = [];
    });
  } catch (error) {
    console.error('Error loading services:', error);
  }
}

async function fetchUserByCard(cardParam) {
  if( !cardParam) return;
  try {
    const res = await fetch('/api/detail-user-by-card',{
      method: 'POST',
      headers: {
        'Content-Type': 'application/json'
      },
      body: JSON.stringify({ cardParam })
    });
    if (!res.ok) throw new Error('Không tìm thấy người dùng');
    const data = await res.json();
    name.value = data.user?.name ?? null;
    phone.value = data.user?.phone ?? null;
  } catch (error) {
    throw new Error(error.message);
  }
}

async function fetchUserByPhone(phoneParam) {
  if( !phoneParam) return;
  try {
    const res = await fetch('/api/detail-user-by-phone',{
      method: 'POST',
      headers: {
        'Content-Type': 'application/json'
      },
      body: JSON.stringify({ phoneParam })
    });
    if (!res.ok) throw new Error('Không tìm thấy người dùng');
    const data = await res.json();
    name.value = data.user?.name ?? null;
    phone.value = data.user?.phone ?? null;
  } catch (error) {
    throw new Error(error.message);
  }
}

async function fetchPackages() {
  try {
    const res = await fetch('/api/packages');
    if (!res.ok) throw new Error('Failed to fetch packages');
    const data = await res.json();
    Object.keys(packages.value).forEach((k) => delete packages.value[k]);
    const tableCode = param.get('table') || param.get('ban');
    let allowedCategory = null;
    if (tableCode) {
      const allTables = Object.entries(tables.value).flatMap(([cat, arr]) =>
        arr.map((t) => ({ ...t, category: cat }))
      );
      const foundTable = allTables.find(
        (t) => t.code.toLowerCase() === tableCode.toLowerCase()
      );

      if (foundTable) {
        if (['vip_room', 'meeting_room'].includes(foundTable.category)) {
          allowedCategory = 'vip';
        } else {
          allowedCategory = 'basic';
        }
      }
    }
    const formatDurationText = (duration) => {
      const mins = Number(duration) || 0;
      if (mins >= 43200) return '1 tháng (30 ngày)';
      if (mins >= 480) return '1 ngày';
      if (mins >= 60 && mins % 60 === 0) return `${mins / 60} giờ`;
      return `${mins} phút`;
    };

    const allActivePackages = [];
    Object.entries(data).forEach(([category, list]) => {
      if (allowedCategory && category !== allowedCategory) return;
      const mapped = list.map((pkg) => ({
        ...pkg,
        durationLabel: formatDurationText(pkg.duration),
        price: Number(pkg.price) || 0,
        free_drinks_count: Number(pkg.free_drinks_count) || 0,
      }));
      packages.value[category] = mapped;
      allActivePackages.push(...mapped);
    });

    // Clear stale package from sessionStorage if deactivated, or refresh with latest price/fields
    if (selectedPackage.value) {
      const freshPkg = allActivePackages.find((p) => p.id === selectedPackage.value.id);
      if (freshPkg) {
        selectedPackage.value = freshPkg;
        sessionStorage.setItem('freeDrinks', Number(freshPkg.free_drinks_count) || 0);
      } else {
        selectedPackage.value = null;
        sessionStorage.setItem('freeDrinks', '0');
      }
      recalculateFree();
    }
  } catch (error) {
    console.error('Error loading packages:', error);
  }
}

async function fetchTables() {
  try {
    const res = await fetch('/api/tables');
    if (!res.ok) throw new Error('Failed to fetch tables');
    const data = await res.json();
    tables.value = data;
  } catch (error) {
    console.error('Error loading tables:', error);
  }
}

async function fetchListBooking() {
  try {
    const res = await fetch('/api/list-booking');
    if (!res.ok) throw new Error('Failed to fetch booking list');
    const data = await res.json();
    bookingList.value = data.bookings;
  } catch (error) {
    console.error('Error loading booking list:', error);
    return [];
  }
}

async function addMemberToColab(name, phone, note, role, imageFile) {
  if (!name || !phone || !role) return;

  try {
    const formData = new FormData();
    formData.append('name', name);
    formData.append('phone', phone);
    formData.append('role', role);
    if (note) formData.append('note', note);
    if (imageFile) formData.append('image', imageFile);

    const res = await fetch('/api/add-member', {
      method: 'POST',
      body: formData
    });

    if (!res.ok) {
      // Nếu Laravel trả lỗi validation 422
      const errorData = await res.json();
      throw errorData;
    }

    const data = await res.json();
    return data;
  } catch (error) {
    console.error('Error adding member to Colab:', error);
    throw error;
  }
}


const filteredTables = computed(() => {
  if (!selectedPackage.value) return tables.value;

  const copy = JSON.parse(JSON.stringify(tables.value));
  const duration = Number(selectedPackage.value.duration) || 0;

  if (selectedPackage.value.category === 'ship') {
    return {};
  }

  if (selectedPackage.value.category === 'vip') {
    Object.keys(copy).forEach(cat => {
      if (!['vip_room', 'meeting_room'].includes(cat)) {
        delete copy[cat];
      }
    });
  } else {
    Object.keys(copy).forEach(cat => {
      if (cat === 'meeting_room' && duration < 240) {
        delete copy[cat];
      }
      if (cat === 'vip_room' && duration < 480) {
        delete copy[cat];
      }
    });
  }

  return copy;
});

function selectTableFromUrl() {
  const tq = param.get('table') || param.get('ban');
  if (!tq || tq.toLowerCase() === 'reception') return;
  const allTables = Object.entries(tables.value).flatMap(([category, arr]) =>
    arr.map((t) => ({ ...t, category }))
  );

  const found = allTables.find((x) => x.code.toLowerCase() === tq.toLowerCase());
  if (found) {
    selectedTable.value = found.code;
    selectedTableId.value = found.id;
    selectedTableCategory.value = found.category || null;
  } else {
    console.warn(`Table ${tq} không tồn tại hoặc đã bị đặt.`);
  }
}

export function useBooking() {
  return {
    packages,
    tables,
    selectedPackage,
    selectedTable,
    selectedTableId,
    selectedTableCategory,
    form,
    services,
    formatVND,
    selectPackage,
    selectTable,
    toggleExtra,
    updateQuantity,
    recalculateFree,
    extras,
    usesExtraOnlyPricing,
    extraLinePrice,
    total,
    endTime,
    resetAll,
    formatCategoryName,
    fetchServices,
    fetchPackages,
    fetchTables,
    selectTableFromUrl,
    param,
    filteredTables,
    start_time,
    end_time,
    name,
    phone,
    fetchUserByCard,
    fetchListBooking,
    bookingList,
    fetchUserByPhone,
    addMemberToColab,
    currentBookingId,
    floor2CustomPrice,
    selectedFloor,
    floor2BookingMode,
    floor2SeatCount,
    floor2SeatsSelected
  };
}
