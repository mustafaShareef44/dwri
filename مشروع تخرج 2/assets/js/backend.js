(() => {
  "use strict";
  const API = "api/index.php?route=";
  let csrf = "";
  let user = null;
  const $ = (selector, root = document) => root.querySelector(selector);
  const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];
  const esc = (s) => String(s ?? "");
  const localDate = (value) => value ? new Date(value).toLocaleString("ar-PS", { dateStyle: "medium", timeStyle: "short" }) : "—";
  const today = () => new Date().toLocaleDateString("en-CA");
  async function request(route, options = {}) {
    const headers = { "Accept": "application/json", ...(options.body ? { "Content-Type": "application/json" } : {}), ...(options.method && options.method !== "GET" ? { "X-CSRF-Token": csrf } : {}), ...(options.headers || {}) };
    const response = await fetch(API + route, { credentials: "same-origin", ...options, headers });
    const data = await response.json().catch(() => ({}));
    if (!response.ok || data.ok === false) throw new Error(data.error || `تعذر إكمال الطلب (${response.status})`);
    return data.data;
  }
  async function init() {
    const session = await request("csrf"); csrf = session.token; user = session.user;
    const page = document.body.dataset.appPage;
    if (page === "auth") return authPage();
    if (page === "setup") return setupPage();
    if (page === "display") return displayPage();
    if (["booking", "staff", "admin"].includes(page)) {
      const role = page === "booking" ? "reviewer" : page;
      if (!user || user.role !== role) {
        location.href = user ? ({ reviewer: "booking.html", staff: "staff.html", admin: "admin.html" }[user.role] || "auth.html") : "auth.html";
        return;
      }
      if (page === "booking") return bookingPage();
      if (page === "staff") return staffPage();
      return adminPage();
    }
  }
  function message(selector, text, error = false) {
    const el = typeof selector === "string" ? $(selector) : selector;
    if (!el) return;
    el.textContent = text;
    el.classList.toggle("is-error", error);
    el.classList.toggle("is-success", !error && !!text);
  }
  function statusLabel(status) { return ({ booked: "محجوز", arrived: "حاضر", called: "تم الاستدعاء", in_service: "قيد الخدمة", completed: "مكتمل", cancelled: "ملغى", no_show: "لم يحضر" })[status] || status; }
  function addLogout() {
    const nav = $(".app-header__inner"); if (!nav || !user) return;
    let actions = $(".app-header__actions", nav);
    if (!actions) {
      actions = document.createElement("div"); actions.className = "app-header__actions";
      const homeLink = $(".app-home-link", nav);
      if (homeLink) { homeLink.before(actions); actions.append(homeLink); }
      else nav.append(actions);
    }
    const name = document.createElement("span"); name.className = "app-user-name"; name.textContent = user.display_name; name.setAttribute("aria-label", `المستخدم: ${user.display_name}`);
    const button = document.createElement("button"); button.className = "button button--outline button-sm app-logout-button"; button.type = "button"; button.textContent = "تسجيل الخروج";
    button.addEventListener("click", async () => { try { await request("auth/logout", { method: "POST", body: "{}" }); location.href = "auth.html"; } catch (e) { alert(e.message); } });
    actions.append(name, button);
  }
  async function authPage() {
    const form = $("#login-form"); if (!form) return;
    const register = $("#register-form");
    form.addEventListener("submit", async (event) => {
      event.preventDefault(); const data = Object.fromEntries(new FormData(form));
      try { const result = await request("auth/login", { method: "POST", body: JSON.stringify(data) }); location.href = ({ reviewer: "booking.html", staff: "staff.html", admin: "admin.html" })[result.user.role]; }
      catch (e) { message("#auth-message", e.message, true); }
    });
    register?.addEventListener("submit", async (event) => {
      event.preventDefault(); const data = Object.fromEntries(new FormData(register));
      try { const result = await request("auth/register", { method: "POST", body: JSON.stringify(data) }); location.href = result.user.role === "reviewer" ? "booking.html" : "auth.html"; }
      catch (e) { message("#register-message", e.message, true); }
    });
    const status = await request("auth/setup-status");
    const setupLink = $("#setup-link"); if (setupLink) setupLink.hidden = !status.available;
    if (user) location.href = ({ reviewer: "booking.html", staff: "staff.html", admin: "admin.html" })[user.role] || "index.html";
  }
  async function setupPage() {
    const status = await request("auth/setup-status");
    if (!status.available) { message("#setup-message", "تم إنشاء حساب المدير الأول مسبقاً.", true); $("#setup-form")?.setAttribute("hidden", ""); return; }
    $("#setup-form")?.addEventListener("submit", async (event) => {
      event.preventDefault(); const data = Object.fromEntries(new FormData(event.currentTarget));
      try { await request("auth/setup-admin", { method: "POST", body: JSON.stringify(data) }); location.href = "admin.html"; }
      catch (e) { message("#setup-message", e.message, true); }
    });
  }
  async function bookingPage() {
    addLogout();
    const serviceSelect = $("#service-select"), slotSelect = $("#slot-select"), form = $("#booking-form");
    const services = await request("services");
    services.forEach((s) => serviceSelect.add(new Option(s.name, s.id)));
    async function loadSlots() {
      slotSelect.replaceChildren(new Option("اختر فترة متاحة", "")); slotSelect.disabled = true;
      if (!serviceSelect.value) return;
      const slots = await request(`slots&service_id=${encodeURIComponent(serviceSelect.value)}`);
      slots.filter((s) => Number(s.remaining) > 0).forEach((s) => slotSelect.add(new Option(`${localDate(s.starts_at)} · متاح ${s.remaining}`, s.id)));
      slotSelect.disabled = false;
      if (slotSelect.options.length === 1) slotSelect.options[0].textContent = "لا توجد فترات متاحة";
    }
    serviceSelect.addEventListener("change", () => loadSlots().catch((e) => message("#booking-message", e.message, true)));
    form.addEventListener("submit", async (event) => {
      event.preventDefault();
      try {
        const result = await request("bookings", { method: "POST", body: JSON.stringify({ service_slot_id: Number(slotSelect.value), request_key: crypto.randomUUID() }) });
        message("#booking-message", `تم الحجز. رقم الدور: ${result.public_code}`); await renderBookings();
      } catch (e) { message("#booking-message", e.message, true); }
    });
    async function renderBookings() {
      const rows = await request("bookings"); const list = $("#booking-list"); list.replaceChildren();
      $("#booking-count").textContent = `${rows.length} حجز`;
      $("#booking-empty").hidden = rows.length > 0;
      rows.forEach((b) => {
        const card = document.createElement("article"); card.className = "booking-card";
        const title = document.createElement("strong"); title.textContent = b.public_code;
        const info = document.createElement("p"); info.textContent = `${b.service_name} · ${localDate(b.starts_at)} · ${statusLabel(b.status)}`;
        card.append(title, info);
        if (b.status === "booked") { const cancel = document.createElement("button"); cancel.className = "button button--outline button-sm"; cancel.textContent = "إلغاء"; cancel.addEventListener("click", async () => { try { await request("bookings/cancel", { method: "POST", body: JSON.stringify({ booking_id: b.id }) }); await renderBookings(); } catch (e) { message("#booking-message", e.message, true); } }); card.append(cancel); }
        list.append(card);
      });
    }
    await renderBookings();
  }
  async function staffPage() {
    addLogout();
    const date = $("#staff-date-filter");
    date.value = today();
    const serviceFilter = $("#staff-service-filter");
    const services = await request("staff/services"); services.forEach((s) => serviceFilter.add(new Option(s.name, s.id)));
    async function refresh() {
      const rows = await request(`staff/queue&date=${date.value}&service_id=${serviceFilter.value || "all"}`);
      const tbody = $("#staff-queue"); tbody.replaceChildren();
      let counts = { booked: 0, arrived: 0, in_service: 0, completed: 0 };
      rows.forEach((b) => { counts[b.status] = (counts[b.status] || 0) + 1; const tr = document.createElement("tr");
        [b.public_code, b.service_name, localDate(b.starts_at), statusLabel(b.status)].forEach((text) => { const td = document.createElement("td"); td.textContent = text; tr.append(td); });
        const action = document.createElement("td");
        const addAction = (label, name, confirmText = "") => { const btn = document.createElement("button"); btn.className = "button button--outline button-sm"; btn.textContent = label; btn.addEventListener("click", () => { if (confirmText && !window.confirm(confirmText)) return; status(b.id, name); }); action.append(btn); };
        if (b.status === "booked") { addAction("تأكيد الحضور", "arrive"); addAction("لم يحضر", "no_show"); }
        if (b.status === "no_show") addAction("إعادته إلى الانتظار", "restore_arrival", "سيعود المراجع إلى آخر قائمة الانتظار، وسيتم التحقق من السعة والحجوزات النشطة. هل تريد المتابعة؟");
        if (b.status === "called") addAction("بدء الخدمة", "start");
        if (b.status === "in_service") addAction("إنهاء الخدمة", "complete");
        tr.append(action); tbody.append(tr);
      });
      $("#staff-empty").hidden = rows.length > 0;
      $("#stat-booked").textContent = counts.booked; $("#stat-arrived").textContent = counts.arrived; $("#stat-service").textContent = (counts.in_service || 0) + (counts.called || 0); $("#stat-complete").textContent = counts.completed;
      const current = rows.find((b) => ["called", "in_service"].includes(b.status));
      $("#current-ticket").textContent = current?.public_code || "—"; $("#current-service").textContent = current?.service_name || "لا يوجد دور قيد الخدمة"; $("#current-status").textContent = current ? statusLabel(current.status) : "لا يوجد دور قيد الخدمة";
      const complete = $("#complete-current"); complete.disabled = !current || current.status !== "in_service"; complete.onclick = () => current && status(current.id, "complete");
      const start = $("#start-current"); if (start) { start.disabled = !current || current.status !== "called"; start.onclick = () => current && status(current.id, "start"); }
    }
    async function status(id, action) { try { await request("staff/bookings/status", { method: "POST", body: JSON.stringify({ booking_id: id, action }) }); await refresh(); message("#staff-message", "تم تحديث حالة الدور."); } catch (e) { message("#staff-message", e.message, true); } }
    date.addEventListener("change", refresh); serviceFilter.addEventListener("change", refresh);
    $("#call-next").addEventListener("click", async () => { try { await request("staff/queue/next", { method: "POST", body: JSON.stringify({ date: date.value, service_id: serviceFilter.value || "all" }) }); await refresh(); message("#staff-message", "تم استدعاء الدور التالي."); } catch (e) { message("#staff-message", e.message, true); } });
    await refresh();
  }
  async function adminPage() {
    addLogout();
    const services = await request("admin/services");
    const serviceSelect = $("#slot-service");
    const activeServices = services.filter((s) => Number(s.is_active) === 1);
    if (serviceSelect) {
      serviceSelect.replaceChildren(new Option("اختر الخدمة", ""));
      activeServices.forEach((s) => serviceSelect.add(new Option(s.name, s.id)));
    }
    const serviceList = $("#service-admin-list");
    if (serviceList) {
      serviceList.replaceChildren();
      services.forEach((service) => {
        const active = Number(service.is_active) === 1;
        const card = document.createElement("article"); card.className = "admin-service-card service-admin-card";
        const top = document.createElement("div"); top.className = "service-admin-card__top";
        const title = document.createElement("h4"); title.className = "heading-6"; title.textContent = service.name;
        const state = document.createElement("span"); state.className = `status-pill ${active ? "status-pill--success" : "status-pill--muted"}`; state.textContent = active ? "نشطة" : "متوقفة";
        top.append(title, state);
        const details = document.createElement("p"); details.className = "service-admin-card__details"; details.textContent = `${service.slot_count} فترة · ${service.booking_count} حجز مرتبط`;
        const toggle = document.createElement("button"); toggle.type = "button"; toggle.className = "button button--outline button-sm"; toggle.textContent = Number(service.is_active) === 1 ? "إيقاف الخدمة" : "إعادة التفعيل";
        toggle.addEventListener("click", async () => {
          try {
            await request("admin/services", { method: "POST", body: JSON.stringify({ action: "set_active", service_id: Number(service.id), is_active: Number(service.is_active) !== 1 }) });
            location.reload();
          } catch (e) { message("#admin-message", e.message, true); }
        });
        const remove = document.createElement("button"); remove.type = "button"; remove.className = "button button--danger-soft button-sm"; remove.textContent = "حذف نهائي";
        remove.addEventListener("click", async () => {
          const warning = `سيتم حذف «${service.name}» نهائياً مع ${service.slot_count} فترة و${service.booking_count} حجز وسجلاتها. حسابات الموظفين والخدمات الأخرى لن تُحذف. لا يمكن التراجع. هل تريد المتابعة؟`;
          if (!window.confirm(warning)) return;
          remove.disabled = true;
          try {
            const result = await request("admin/services", { method: "POST", body: JSON.stringify({ action: "delete", service_id: Number(service.id) }) });
            message("#admin-message", `حُذفت الخدمة وفتراتها (${result.deleted_slots}) وحجوزاتها (${result.deleted_bookings}).`);
            location.reload();
          } catch (e) { remove.disabled = false; message("#admin-message", e.message, true); }
        });
        const actions = document.createElement("div"); actions.className = "service-admin-card__actions"; actions.append(toggle, remove);
        card.append(top, details, actions); serviceList.append(card);
      });
    }
    const slotForm = $("#slot-form");
    slotForm?.addEventListener("submit", async (event) => { event.preventDefault(); const data = Object.fromEntries(new FormData(slotForm)); data.service_id = Number(data.service_id); data.capacity = Number(data.capacity); try { await request("admin/slots", { method: "POST", body: JSON.stringify(data) }); message("#slots-message", "تمت إضافة الفترة."); slotForm.reset(); await renderSlots(); } catch (e) { message("#slots-message", e.message, true); } });
    const serviceForm = $("#service-form");
    serviceForm?.addEventListener("submit", async (event) => {
      event.preventDefault();
      const form = event.currentTarget;
      const data = Object.fromEntries(new FormData(form));
      try {
        await request("admin/services", { method: "POST", body: JSON.stringify(data) });
        form.reset();
        message("#admin-message", "تمت إضافة الخدمة.");
        location.reload();
      } catch (e) { message("#admin-message", e.message, true); }
    });
    const staffForm = $("#employee-form");
    if (staffForm) {
      const serviceChecks = $("#staff-service-options"); activeServices.forEach((s) => { const label = document.createElement("label"); label.className = "form-check"; const input = document.createElement("input"); input.type = "checkbox"; input.name = "service_ids"; input.value = s.id; label.append(input, document.createTextNode(` ${s.name}`)); serviceChecks?.append(label); });
      staffForm.addEventListener("submit", async (event) => { event.preventDefault(); const fd = new FormData(staffForm); const data = Object.fromEntries(fd); data.service_ids = fd.getAll("service_ids").map(Number); try { await request("admin/staff", { method: "POST", body: JSON.stringify(data) }); message("#employee-message", "تم إنشاء حساب الموظف."); staffForm.reset(); await renderStaff(); } catch (e) { message("#employee-message", e.message, true); } });
    }
    async function renderSlots() {
      const dateInput = $("#admin-slot-date"); const date = dateInput?.value || today();
      const rows = await request(`admin/slots&date=${date}`); const host = $("#admin-services"); host.replaceChildren();
      if (!rows.length) { host.textContent = "لا توجد فترات في هذا التاريخ."; return; }
      rows.forEach((s) => { const row = document.createElement("div"); row.className = "admin-service-card"; const title = document.createElement("p"); title.textContent = `${s.service_name} · ${localDate(s.starts_at)} · ${s.booked_count}/${s.capacity}`; const capacity = document.createElement("input"); capacity.type = "number"; capacity.min = "1"; capacity.max = "500"; capacity.value = s.capacity; capacity.setAttribute("aria-label", "السعة"); const open = document.createElement("input"); open.type = "checkbox"; open.checked = Number(s.is_open) === 1; const label = document.createElement("label"); label.append(open, document.createTextNode(" مفتوحة")); const save = document.createElement("button"); save.type = "button"; save.className = "button button--outline button-sm"; save.textContent = "حفظ"; save.onclick = async () => { try { await request("admin/slots", { method: "POST", body: JSON.stringify({ action: "update", slot_id: Number(s.id), capacity: Number(capacity.value), is_open: open.checked }) }); message("#slots-message", "تم حفظ إعدادات الفترة."); await renderSlots(); } catch (e) { message("#slots-message", e.message, true); } }; row.append(title, capacity, label, save); host.append(row); });
    }
    async function renderStaff() {
      const rows = await request("admin/staff");
      const host = $("#admin-staff-list");
      if (!host) return;
      host.replaceChildren();
      $("#admin-staff-empty").hidden = rows.length > 0;
      rows.forEach((staff) => {
        const card = document.createElement("article"); card.className = "employee-assignment-card";
        const heading = document.createElement("div"); heading.className = "employee-assignment-card__heading";
        const name = document.createElement("h3"); name.className = "heading-6"; name.textContent = staff.display_name;
        const username = document.createElement("span"); username.className = "caption-2"; username.textContent = staff.username;
        heading.append(name, username);
        const fieldset = document.createElement("fieldset"); fieldset.className = "employee-assignment-card__services";
        const legend = document.createElement("legend"); legend.className = "caption-1"; legend.textContent = "الخدمات المسندة"; fieldset.append(legend);
        const assigned = new Set(String(staff.service_ids || "").split(",").filter(Boolean).map(Number));
        if (activeServices.length) {
          activeServices.forEach((service) => {
            const label = document.createElement("label"); label.className = "employee-service-option";
            const checkbox = document.createElement("input"); checkbox.type = "checkbox"; checkbox.value = service.id; checkbox.checked = assigned.has(Number(service.id));
            label.append(checkbox, document.createTextNode(service.name)); fieldset.append(label);
          });
        } else {
          const note = document.createElement("p"); note.className = "caption-2"; note.textContent = "أضف خدمة وفعّلها أولاً."; fieldset.append(note);
        }
        const actions = document.createElement("div"); actions.className = "employee-assignment-card__actions";
        const save = document.createElement("button"); save.type = "button"; save.className = "button button--primary button-sm"; save.textContent = "حفظ إسناد الخدمات"; save.disabled = activeServices.length === 0;
        const result = document.createElement("span"); result.className = "caption-2"; result.setAttribute("role", "status"); result.setAttribute("aria-live", "polite");
        save.addEventListener("click", async () => {
          save.disabled = true;
          try {
            const service_ids = $$('input[type="checkbox"]', fieldset).filter((input) => input.checked).map((input) => Number(input.value));
            await request("admin/staff", { method: "POST", body: JSON.stringify({ action: "assign_services", staff_id: Number(staff.id), service_ids }) });
            result.textContent = "تم حفظ الإسناد. حدّث لوحة الموظف لتظهر الخدمة."; result.classList.remove("is-error"); result.classList.add("is-success");
          } catch (e) { result.textContent = e.message; result.classList.remove("is-success"); result.classList.add("is-error"); }
          finally { save.disabled = false; }
        });
        actions.append(save, result); card.append(heading, fieldset, actions); host.append(card);
      });
    }
    const reportDate = $("#admin-report-date"); if (reportDate) { reportDate.replaceChildren(new Option("اليوم", today())); reportDate.addEventListener("change", renderReport); }
    const slotDate = $("#admin-slot-date"); if (slotDate) { slotDate.value = today(); slotDate.addEventListener("change", renderSlots); }
    async function renderReport() { const d = reportDate?.value || today(); const report = await request(`admin/reports&date=${d}`); const counts = {}; report.rows.forEach((r) => counts[r.status] = (counts[r.status] || 0) + Number(r.total)); $("#admin-stat-total").textContent = Object.entries(counts).filter(([k]) => k !== "cancelled").reduce((a, [,v]) => a + v, 0); $("#admin-stat-complete").textContent = counts.completed || 0; $("#admin-stat-cancelled").textContent = counts.cancelled || 0; $("#admin-stat-no-show").textContent = counts.no_show || 0; }
    await Promise.all([renderSlots(), renderStaff(), renderReport()]);
  }
  async function displayPage() {
    const refresh = async () => { try { const data = await request(`public/queue&date=${today()}`); $("#display-current-ticket").textContent = data.current?.public_code || "—"; $("#display-current-service").textContent = data.current?.service_name || "لا يوجد دور مستدعى حالياً"; const list = $("#display-next-list"); list.replaceChildren(); data.waiting.forEach((item) => { const row = document.createElement("div"); row.className = "display-next-item"; const code = document.createElement("strong"); code.textContent = item.public_code; const svc = document.createElement("span"); svc.textContent = item.service_name; row.append(code, svc); list.append(row); }); $("#display-waiting-count").textContent = `${data.waiting.length} أدوار منتظرة`; $("#display-empty").hidden = data.waiting.length > 0; $("#display-updated").textContent = `آخر تحديث: ${new Date().toLocaleTimeString("ar-PS")}`; } catch (_) { $("#display-current-service").textContent = "تعذر الاتصال بالخادم المحلي"; } };
    await refresh(); window.setInterval(refresh, 8000);
  }
  init().catch((error) => { const banner = $("[data-app-error]") || $(".prototype-banner"); if (banner) banner.textContent = error.message; else console.error(error); });
})();
