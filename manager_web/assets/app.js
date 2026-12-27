const app=document.getElementById('app');
const securityFlow = { challengeId: null, maskedDestination: '', contactType: 'email', identity: '' };
const state = {
    messes: [],
    messDbId: null,
    page: 'login',
    manager: '',
    mess: 'Loading mess...',
    messId: '—',
    activeMembers: 0,
    messCapacity: 0,
    messAddress: '',
    messLatitude: '',
    messLongitude: '',
    members: [],
    requests: [],
    payments: [],
    expenses: [],
    expensePayments: [],
    duties: [],
    issues: [],
    movement: [],
    menu: {
        breakfast: '',
        lunch: '',
        dinner: ''
    },
    selectedMemberId: null,
    editingRentMemberId: null,
    confirmRemoveMemberId: null,
    selectedIssueId: null,
    issueFilter: 'All'
};
function getLocalDateString(date = new Date()) {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');

    return `${year}-${month}-${day}`;
}

function getBangladeshMonthString(date = new Date()) {
    const parts = new Intl.DateTimeFormat('en-US', {
        timeZone: 'Asia/Dhaka',
        year: 'numeric',
        month: '2-digit'
    }).formatToParts(date);
    const year = parts.find(part => part.type === 'year')?.value || '';
    const month = parts.find(part => part.type === 'month')?.value || '';

    return `${year}-${month}`;
}

function getBangladeshDateString(date = new Date()) {
    const parts = new Intl.DateTimeFormat('en-US', {
        timeZone: 'Asia/Dhaka',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit'
    }).formatToParts(date);
    const year = parts.find(part => part.type === 'year')?.value || '';
    const month = parts.find(part => part.type === 'month')?.value || '';
    const day = parts.find(part => part.type === 'day')?.value || '';

    return `${year}-${month}-${day}`;
}

// API timestamps without an offset are UTC (the backend database session is UTC).
// Parsing them explicitly avoids treating UTC clock values as Bangladesh local time.
function parseApiTimestamp(value) {
    const raw = String(value ?? '').trim();
    if (!raw) return new Date(Number.NaN);

    const normalized = raw.includes('T') ? raw : raw.replace(' ', 'T');
    const hasTimezone = /(?:Z|[+-]\d{2}:?\d{2})$/i.test(normalized);

    return new Date(hasTimezone ? normalized : `${normalized}Z`);
}

// Resolve date-only values directly and UTC API timestamps in the Bangladesh calendar.
function getBangladeshMonthOf(value) {
    const raw = String(value ?? '').trim();
    if (!raw) return '';
    if (/^\d{4}-\d{2}(?:-\d{2})?$/.test(raw)) return raw.slice(0, 7);

    const parsed = parseApiTimestamp(raw);
    return Number.isNaN(parsed.getTime()) ? raw.slice(0, 7) : getBangladeshMonthString(parsed);
}

function getBangladeshDateOf(value) {
    const raw = String(value ?? '').trim();
    if (!raw) return '';
    if (/^\d{4}-\d{2}-\d{2}$/.test(raw)) return raw;

    const parsed = parseApiTimestamp(raw);
    return Number.isNaN(parsed.getTime()) ? raw.slice(0, 10) : getBangladeshDateString(parsed);
}

function previousSixMonthKeys() {
    const [year, month] = getBangladeshMonthString().split('-').map(Number);
    return Array.from({ length: 6 }, (_, index) => {
        const date = new Date(Date.UTC(year, month - 1 - (5 - index), 1));
        return `${date.getUTCFullYear()}-${String(date.getUTCMonth() + 1).padStart(2, '0')}`;
    });
}

function reportMonthLabel(monthKey) {
    const [year, month] = String(monthKey).split('-').map(Number);
    return new Intl.DateTimeFormat('en-BD', {
        month: 'short',
        year: '2-digit',
        timeZone: 'UTC'
    }).format(new Date(Date.UTC(year, month - 1, 1)));
}

function monthlyReportChart(title, description, months, series, valueType = 'number') {
    const values = series.flatMap(item => item.values.map(value => Math.max(0, Number(value || 0))));
    const maximum = Math.max(1, ...values);
    const formatValue = value => valueType === 'money'
        ? money(value)
        : Math.round(Number(value || 0)).toLocaleString('en-BD');

    const legend = series.map((item, index) => `
        <span class="report-chart-legend-item">
            <i class="report-chart-swatch report-chart-bar-${index % 4}"></i>
            ${esc(item.label)}
        </span>
    `).join('');

    const monthBars = months.map((month, monthIndex) => {
        const label = reportMonthLabel(month);
        const descriptionForMonth = series.map(item =>
            `${item.label}: ${formatValue(item.values[monthIndex] || 0)}`
        ).join(', ');
        const bars = series.map((item, seriesIndex) => {
            const value = Math.max(0, Number(item.values[monthIndex] || 0));
            const height = value > 0 ? Math.max(3, (value / maximum) * 100) : 0;
            return `<span class="report-chart-bar report-chart-bar-${seriesIndex % 4}"
                style="height:${height.toFixed(1)}%"
                title="${esc(item.label)} · ${esc(label)}: ${esc(formatValue(value))}"></span>`;
        }).join('');

        return `
            <div class="report-chart-month" role="img"
                aria-label="${esc(label)}: ${esc(descriptionForMonth)}">
                <div class="report-chart-bars">${bars}</div>
                <span class="report-chart-month-label">${esc(label)}</span>
            </div>
        `;
    }).join('');

    return `
        <section class="card report-chart-card">
            <h3>${esc(title)}</h3>
            <p class="subtle">${esc(description)}</p>
            <div class="report-chart-legend">${legend}</div>
            <div class="report-chart-months">${monthBars}</div>
        </section>
    `;
}

function buildMonthlySeries(items, dateGetter, valueGetter, months) {
    const totals = Object.fromEntries(months.map(month => [month, 0]));
    (Array.isArray(items) ? items : []).forEach(item => {
        const month = getBangladeshMonthOf(dateGetter(item));
        if (!Object.prototype.hasOwnProperty.call(totals, month)) return;
        totals[month] += Number(valueGetter(item) || 0);
    });
    return months.map(month => Number(totals[month].toFixed(2)));
}

let menuDate = getLocalDateString();
let reportMonth = getBangladeshMonthString();
let savedMenus = [];
let weeklyMenuTemplates = [];
let selectedTemplateDay = new Date().getDay();
const WEEKDAY_LABELS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
let mealPlans = [];
let mealPrices = { breakfast: 30, lunch: 50, dinner: 40 };
let mealWallets = [];
let mealWalletTopupRequests = [];
let mealFoodExpenses = [];
let receiptScanDraft = null;
let receiptScanPreviewUrl = '';
let messFinanceData = { month: getLocalDateString().slice(0, 7), history: [] };
let mealServingDate = getLocalDateString();
let mealServingType = 'breakfast';
let mealServingRoster = [];
let mealServingConfirmation = null;
let staffMembers = [];
let mealRatings = [];
let expandedMealRatingDates = new Set();
let expandedMealRatingComments = new Set();
let actualMealRecords = [];
let gateRecords = [];
let gateAuditLogs = [];
let cleaningDuties = [];
let recentActivities = [];
let expenseShares = [];
let messBlocks = [];
let messFloors = [];
let expenseScopeType = 'mess', expenseBlockId = '', expenseFloorId = '';
let cleaningScopeType = 'mess', cleaningBlockId = '', cleaningFloorId = '';
let locationEditMemberId = null, locationEditBlockId = '', locationEditFloorId = '';

function blockOptionsForFloor(floorId, selectedBlockId = '') {
    return messBlocks
        .filter(block => Number(block.floor_id) === Number(floorId))
        .map(block => `<option value="${Number(block.id)}" ${Number(block.id) === Number(selectedBlockId) ? 'selected' : ''}>${esc(block.name)}</option>`)
        .join('');
}

function areaScopeFields(prefix, scopeType, blockId, floorId) {
    const floorOptions = messFloors.map(floor =>
        `<option value="${Number(floor.id)}" ${Number(floor.id) === Number(floorId) ? 'selected' : ''}>${esc(floor.name)}</option>`
    ).join('');
    const blocks = blockOptionsForFloor(floorId, blockId);
    return `
        <div class="field"><label>Area</label>
            <select id="${prefix}ScopeType" name="scope_type" required>
                <option value="mess" ${scopeType === 'mess' ? 'selected' : ''}>Whole mess</option>
                <option value="floor" ${scopeType === 'floor' ? 'selected' : ''}>One floor</option>
                <option value="block" ${scopeType === 'block' ? 'selected' : ''}>One block</option>
            </select>
        </div>
        ${scopeType !== 'mess' ? `
            <div class="field"><label>Floor</label>
                <select id="${prefix}FloorId" name="floor_id" required>
                    <option value="">Select a floor</option>${floorOptions}
                </select>
            </div>` : ''}
        ${scopeType === 'block' ? `
            <div class="field"><label>Block</label>
                <select id="${prefix}BlockId" name="block_id" required ${floorId ? '' : 'disabled'}>
                    <option value="">Select a block</option>${blocks}
                </select>
            </div>` : ''}
        ${scopeType !== 'mess' && !messFloors.length ? '<p class="subtle">Create floors and then add blocks under them in Manage mess first.</p>' : ''}
    `;
}

const money=n=>'৳'+Number(n).toLocaleString('en-BD');
const esc=s=>String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const total=()=>state.expenses.reduce((s,x)=>s+x[1],0);
const per=()=>Math.ceil(total()/Math.max(1,state.members.filter(m=>m[4]==='Active').length));
const pages=[
    'Dashboard',
    'Manage mess',
    'Members',
    'Guard Management',
    'Rent & payments',
    'Shared bills',
    'Meals & menu',
    'Meal Finance',
    'AI Receipt Scanner',
    'Cleaning',
    'Entry / exit',
    'Issues & comments',
    'Reports'
];

// Friendly browser routes for the manager portal. The app remains a single-page app.
const managerPageRoutes = {
    login: '/login',
    signup: '/signup',
    forgot: '/forgot-password',
    'reset-password': '/reset-password',
    'verify-registration': '/verify-registration',
    account: '/account',
    'Gate audit preview': '/gate-audit',
    Dashboard: '/dashboard',
    'Manage mess': '/manage-mess',
    Members: '/members',
    'Guard Management': '/guards',
    'Rent & payments': '/rent-payments',
    'Shared bills': '/shared-bills',
    'Meals & menu': '/meals',
    'Meal Finance': '/meal-finance',
    'AI Receipt Scanner': '/receipt-scanner',
    Cleaning: '/cleaning',
    'Entry / exit': '/entry-exit',
    'Issues & comments': '/issues',
    Reports: '/reports'
};
const managerRoutePages = new Map(
    Object.entries(managerPageRoutes).map(([page, route]) => [route, page])
);
const managerAuthPages = new Set([
    'login', 'signup', 'forgot', 'reset-password', 'verify-registration'
]);

function managerPageFromPath(pathname) {
    const trimmed = String(pathname || '/').replace(/\/+$/, '') || '/';
    if (trimmed.toLowerCase() === '/notices') return 'Issues & comments';
    return managerRoutePages.get(trimmed.toLowerCase()) || null;
}

function managerRouteForPage(page) {
    return managerPageRoutes[page] || '/dashboard';
}

function syncManagerPageUrl() {
    const destination = managerRouteForPage(state.page);
    if (window.location.pathname !== destination) {
        window.history.replaceState(
            { smartMessPage: state.page },
            '',
            destination
        );
    }
}

function pushManagerPageUrl(page) {
    const destination = managerRouteForPage(page);
    if (window.location.pathname !== destination) {
        window.history.pushState(
            { smartMessPage: page },
            '',
            destination
        );
    }
}

function isManagerContentPage(page) {
    return pages.includes(page) || page === 'account' || page === 'Gate audit preview';
}

function savedManagerPage() {
    const saved = localStorage.getItem('smartmess_manager_page');
    const migrated = saved === 'Staff Management'
        ? 'Guard Management'
        : saved === 'Manager Notices'
            ? 'Issues & comments'
            : saved;
    return pages.includes(migrated) ? migrated : 'Dashboard';
}

window.addEventListener('popstate', () => {
    const requestedPage = managerPageFromPath(window.location.pathname);
    const hasSession = Boolean(localStorage.getItem('smartmess_api_token'));

    if (!hasSession) {
        state.page = managerAuthPages.has(requestedPage) ? requestedPage : 'login';
    } else if (isManagerContentPage(requestedPage)) {
        state.page = requestedPage;
    } else {
        state.page = savedManagerPage();
    }

    render();
});
function pill(text,kind='green'){return `<span class="pill ${kind}">${esc(text)}</span>`}
function button(text,action,cls=''){return `<button class="btn ${cls}" data-action="${action}">${text}</button>`}

// Shared See more / See less controls for long manager-page lists.
let expandedDataLists = new Set();
const DEFAULT_VISIBLE_ROWS = 3;

function sortNewestFirst(items, dateKeys) {
    return [...(Array.isArray(items) ? items : [])].sort((a, b) => {
        const timestamp = item => {
            for (const key of dateKeys) {
                if (!item || !item[key]) continue;
                const value = String(item[key]).trim();
                const parsed = /^\d{4}-\d{2}-\d{2}$/.test(value)
                    ? new Date(`${value}T00:00:00`).getTime()
                    : parseApiTimestamp(value).getTime();
                if (Number.isFinite(parsed)) return parsed;
            }
            return 0;
        };
        return timestamp(b) - timestamp(a);
    });
}

function seeMoreControl(key, total, limit = DEFAULT_VISIBLE_ROWS) {
    if (total <= limit) return '';
    const expanded = expandedDataLists.has(key);
    const remaining = Math.max(0, total - limit);
    return `
        <div class="see-more-control">
            <button
                type="button"
                class="btn outline small"
                data-action="toggle-see-more-${key}"
                aria-expanded="${expanded ? 'true' : 'false'}"
            >${expanded ? 'See less' : `See more (${remaining} more)`}</button>
        </div>
    `;
}

function renderLimitedItems(items, key, renderItem, limit = DEFAULT_VISIBLE_ROWS) {
    const list = Array.isArray(items) ? items : [];
    const visible = expandedDataLists.has(key) ? list : list.slice(0, limit);
    return `
        <div class="see-more-items">
            ${visible.map(renderItem).join('')}
        </div>
        ${seeMoreControl(key, list.length, limit)}
    `;
}

function renderLimitedTableRows(items, key, renderRow, colSpan, emptyRow, limit = DEFAULT_VISIBLE_ROWS) {
    const list = Array.isArray(items) ? items : [];
    if (!list.length) return emptyRow || '';
    const visible = expandedDataLists.has(key) ? list : list.slice(0, limit);
    const control = seeMoreControl(key, list.length, limit);
    return `
        ${visible.map(renderRow).join('')}
        ${control ? `<tr class="see-more-table-row"><td colspan="${colSpan}">${control}</td></tr>` : ''}
    `;
}

function sidebar(){return `<aside class="sidebar"><div class="brand">SmartMess <span style="color:#8ed8bd">AI</span></div><nav class="nav">${pages.map(p=>`<button data-page="${p}" class="${state.page===p?'active':''}">${p}</button>`).join('')}</nav><div class="side-foot">
    Manager portal · Connected
    <br>
    ${esc(state.mess)} · ${esc(state.messId)}
</div></aside>`}
function activeMessSelector() {
    if (!Array.isArray(state.messes) || state.messes.length === 0) return '';
    const options = state.messes.map(mess => `
        <option value="${Number(mess.id)}" ${Number(mess.id) === Number(state.messDbId) ? 'selected' : ''}>
            ${esc(mess.name)} · ${esc(mess.mess_code)}
        </option>
    `).join('');
    return `
        <label style="display:flex;align-items:center;gap:7px;font-size:13px;color:#52645d">
            <span>Active mess</span>
            <select id="activeMessSelector" aria-label="Switch active mess"
                    style="max-width:245px;min-width:150px;padding:8px 10px;border:1px solid #cbd8d2;border-radius:9px;background:#fff;color:#17352b">
                ${options}
            </select>
        </label>
    `;
}
function shell(title,body){return `
    <div class="layout">
        ${sidebar()}
        <main class="main">
            <div class="topline" style="flex-wrap:wrap">
                <h1>${title}</h1>
                <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
                    ${activeMessSelector()}
                    <button type="button" class="btn outline small" data-page="account">Account settings</button>
                    <div class="subtle">${esc(state.mess)} · ${esc(state.messId)} · <span id="todayLabel"></span></div>
                    <button type="button" class="btn outline small" data-action="logout"
                        style="color:#a13f3f;border-color:#dca5a5;white-space:nowrap">Log out</button>
                </div>
            </div>
            ${body}
        </main>
    </div>
`}
function login() {
  return `
    <div class="auth-shell">
      <section class="auth-brand">
        <div style="font-weight:800">SmartMess AI</div>
        <div style="margin-top:auto">
          <h1>Manager portal</h1>
          <p>Run members, rent, shared bills, meals and gate records for your mess in one place.</p>
        </div>
        <small>Students and guards use the mobile app.</small>
      </section>

      <section class="auth-form-area">
        <form class="auth-card" id="loginForm">
          <h2>Log in</h2>

          <div class="field">
            <label>Login ID / Email</label>
            <input
              name="identity"
              type="text"
              placeholder="Enter your Login ID or email address"
              required
            >
          </div>

          <div class="field">
            <label>Password</label>
            <input
              name="password"
              type="password"
              placeholder="Enter your password"
              required
            >
          </div>

          <button class="btn" style="width:100%">
            Log in
          </button>

          <p style="text-align:center">
            <a href="#" data-action="forgot-password">Forgot password?</a>
          </p>

          <p class="subtle" style="text-align:center">
            New manager?
          </p>

          <button
            type="button"
            class="btn outline"
            style="width:100%"
            data-page="signup"
          >
            Create account
          </button>
        </form>
      </section>
    </div>
  `;
}

function signup() {
  return `
    <div class="auth-shell">
      <section class="auth-brand">
        <div style="font-weight:800">SmartMess AI</div>
        <div style="margin-top:auto">
          <h1>Manager portal</h1>
          <p>Manage your student mess using one platform.</p>
        </div>
        <small>Students and guards use the mobile app.</small>
      </section>

      <section class="auth-form-area">
        <form class="auth-card" id="signupForm">
          <h2>Create manager account</h2>

          <div class="field">
            <label>Full name</label>
            <input name="full_name" type="text" required>
          </div>

          <div class="field">
            <label>Login ID</label>
            <input name="login_id" type="text" required>
          </div>

          <div class="field">
            <label>Email address (required for verification)</label>
            <input name="email" type="email" required>
          </div>

          <div class="field">
            <label>Phone</label>
            <input name="phone" type="tel">
          </div>

          <p class="subtle">We will send a verification code to your email address. Your phone number is optional and does not require verification.</p>

          <div class="field">
            <label>Password (at least 8 characters)</label>
            <input name="password" type="password" required>
          </div>

          <button class="btn" style="width:100%">
            Create account
          </button>

          <p class="subtle">
            You will set up your mess after signing up.
          </p>

          <p style="text-align:center">
            <a href="#" data-page="login">
              Already have an account? Log in
            </a>
          </p>
        </form>
      </section>
    </div>
  `;
}


function forgotPasswordPage() {
  return '<div class="auth-shell"><section class="auth-brand"><div style="font-weight:800">SmartMess AI</div><div style="margin-top:auto"><h1>Account recovery</h1><p>Reset your password using the email address registered with your account.</p></div></section>' +
    '<section class="auth-form-area"><form class="auth-card" id="forgotPasswordForm"><h2>Forgot password?</h2>' +
    '<div class="field"><label>Login ID / Registered email</label><input name="identity" value="' + esc(securityFlow.identity) + '" required></div>' +
    '<p class="subtle">We will send a verification code to your registered email address.</p>' +
    '<button class="btn" style="width:100%">Send verification code</button><p class="subtle">For security, the confirmation message is the same whether or not the account exists.</p>' +
    '<p style="text-align:center"><a href="#" data-page="login">Back to login</a></p></form></section></div>';
}
function resetPasswordPage() {
  return '<div class="auth-shell"><section class="auth-brand"><div style="font-weight:800">SmartMess AI</div><div style="margin-top:auto"><h1>Set a new password</h1><p>Enter the code sent to your recovery contact.</p></div></section>' +
    '<section class="auth-form-area"><form class="auth-card" id="resetPasswordForm"><h2>Verify and reset password</h2><p class="subtle">The verification code expires in 10 minutes.</p>' +
    '<div class="field"><label>Six-digit OTP</label><input name="otp" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" required></div>' +
    '<div class="field"><label>New password (at least 8 characters)</label><input name="new_password" type="password" minlength="8" required></div>' +
    '<button class="btn" style="width:100%">Reset password</button></form></section></div>';
}
function registrationVerificationPage() {
  return '<div class="auth-shell"><section class="auth-brand"><div style="font-weight:800">SmartMess AI</div><div style="margin-top:auto"><h1>Verify your manager account</h1><p>Verify your email address before creating your account.</p></div></section>' +
    '<section class="auth-form-area"><form class="auth-card" id="verifyRegistrationForm"><h2>Enter email verification code</h2>' +
    '<p class="subtle">We sent a six-digit code to ' + esc(securityFlow.maskedDestination) + '. The code expires in 10 minutes.</p>' +
    '<div class="field"><label>Six-digit OTP</label><input name="otp" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" required></div>' +
    '<button class="btn" style="width:100%">Verify and create account</button><p style="text-align:center"><a href="#" data-action="back-to-login">Back to login</a></p></form></section></div>';
}
function accountSettingsPage() {
  let user = {};
  try {
    user = JSON.parse(localStorage.getItem('smartmess_user') || '{}') || {};
  } catch (error) {
    console.warn('Saved manager profile could not be read:', error);
  }

  const contactStatus = (value, verifiedAt) => {
    if (!value) return 'Not added';
    return verifiedAt ? 'Verified' : 'Not verified';
  };

  if (securityFlow.challengeId) {
    return shell('Verify contact',
      '<section class="card">' +
        '<h2>Verify new email address</h2>' +
        '<p class="subtle">Enter the six-digit code sent to ' + esc(securityFlow.maskedDestination) + '. The code expires in 10 minutes.</p>' +
        '<form id="verifyContactForm">' +
          '<div class="field"><label>Verification code</label><input name="otp" maxlength="6" inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code" required></div>' +
          '<button class="btn" type="submit">Verify contact</button> ' +
          '<button type="button" class="btn outline" data-action="cancel-contact-change">Cancel</button>' +
        '</form>' +
      '</section>'
    );
  }

  return shell('Account settings',
    '<section class="card">' +
      '<h2>Personal details</h2>' +
      '<p class="subtle">Update your manager profile. Your Login ID cannot be changed.</p>' +
      '<form id="updateManagerProfileForm">' +
        '<div class="field"><label>Full name</label><input name="full_name" type="text" maxlength="120" value="' + esc(user.full_name || '') + '" autocomplete="name" required></div>' +
        '<div class="field"><label>Login ID</label><input type="text" value="' + esc(user.login_id || '') + '" readonly disabled></div>' +
        '<button class="btn" type="submit">Save personal details</button>' +
      '</form>' +
    '</section>' +
    '<section class="card" style="margin-top:16px">' +
      '<h2>Email address</h2>' +
      '<p class="subtle">Your email is used for account verification and password recovery. Changing it requires an OTP sent to the new email address.</p>' +
      '<div class="rowline"><span>Current email</span><strong>' + esc(user.email || 'Not provided') + '</strong></div>' +
      '<p class="subtle">Email status: ' + contactStatus(user.email, user.email_verified_at) + '</p>' +
      '<form id="changeContactForm" style="margin-top:18px">' +
        '<div class="field"><label>New email address</label><input name="value" type="email" autocomplete="email" required></div>' +
        '<button class="btn" type="submit">Send email verification code</button>' +
      '</form>' +
    '</section>' +
    '<section class="card" style="margin-top:16px">' +
      '<h2>Phone number</h2>' +
      '<p class="subtle">Phone numbers are optional profile information. They are saved without OTP verification and cannot be used to log in or recover an account.</p>' +
      '<form id="updateManagerPhoneForm">' +
        '<div class="field"><label>Phone number</label><input name="value" type="tel" value="' + esc(user.phone || '') + '" autocomplete="tel"></div>' +
        '<button class="btn" type="submit">Save phone number</button>' +
      '</form>' +
    '</section>' +
    '<section class="card" style="margin-top:16px">' +
      '<h2>Change password</h2>' +
      '<p class="subtle">Use your current password to set a new password. The new password must contain at least 8 characters.</p>' +
      '<form id="changeManagerPasswordForm">' +
        '<div class="field"><label>Current password</label><input name="current_password" type="password" autocomplete="current-password" required></div>' +
        '<div class="field"><label>New password</label><input name="new_password" type="password" minlength="8" autocomplete="new-password" required></div>' +
        '<div class="field"><label>Confirm new password</label><input name="confirm_password" type="password" minlength="8" autocomplete="new-password" required></div>' +
        '<button class="btn" type="submit">Update password</button>' +
      '</form>' +
    '</section>'
  );
}
function dashboard() {
    const pendingRequests = state.requests || [];

    const pendingRentPayments = (state.payments || [])
        .filter(payment => payment[5] === 'Submitted');

    const pendingBillPayments = (state.expensePayments || [])
        .filter(payment => payment[6] === 'Submitted');

    const now = new Date();
    const currentMonth =
        `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;

    // Calculate tomorrow's date for the meal-planning overview.
    const tomorrowDate = new Date();
    tomorrowDate.setDate(tomorrowDate.getDate() + 1);
    const tomorrow = getLocalDateString(tomorrowDate);
    const tomorrowLabel = tomorrowDate.toLocaleDateString('en-GB', {
        weekday: 'short',
        day: '2-digit',
        month: 'short'
    });

    // Show tomorrow's student selections without AI demand estimates.
    const activeMemberIds = new Set(
        (state.members || [])
            .filter(member => member[4] === 'Active')
            .map(member => Number(member[5]))
            .filter(Number.isFinite)
    );
    const activeMemberCount = activeMemberIds.size;
    const tomorrowPlans = (mealPlans || []).filter(plan =>
        String(plan.plan_date || '').slice(0, 10) === tomorrow &&
        activeMemberIds.has(Number(plan.membership_id))
    );
    const mealTypes = [
        { key: 'breakfast', label: 'Breakfast' },
        { key: 'lunch', label: 'Lunch' },
        { key: 'dinner', label: 'Dinner' }
    ];
    const mealStats = mealTypes.map(meal => {
        const planned = tomorrowPlans.filter(plan =>
            Number(plan[meal.key]) === 1 || plan[meal.key] === true
        ).length;
        const plannedBarWidth = activeMemberCount > 0
            ? Math.max(0, Math.min(100, Math.round((planned / activeMemberCount) * 100)))
            : 0;
        return { ...meal, planned, plannedBarWidth };
    });
    const planChart = mealStats.map(meal => `
        <div class="chart-col">
            <div class="chart-bar" style="height:${meal.plannedBarWidth}%"></div>
            <strong>${meal.planned}</strong>
            <small>${meal.label}</small>
        </div>
    `).join('');


    // Show today's meal selections made by active students.
    const todayDate = new Date();
    const today = getLocalDateString(todayDate);
    const todayLabel = todayDate.toLocaleDateString('en-GB', {
        weekday: 'short',
        day: '2-digit',
        month: 'short'
    });
    const todayPlans = (mealPlans || []).filter(plan =>
        String(plan.plan_date || '').slice(0, 10) === today &&
        activeMemberIds.has(Number(plan.membership_id))
    );
    const todayMealStats = mealTypes.map(meal => {
        const planned = todayPlans.filter(plan =>
            Number(plan[meal.key]) === 1 || plan[meal.key] === true
        ).length;
        const plannedBarWidth = activeMemberCount > 0
            ? Math.max(0, Math.min(100, Math.round((planned / activeMemberCount) * 100)))
            : 0;
        return { ...meal, planned, plannedBarWidth };
    });
    const totalMealsOnToday = todayMealStats.reduce(
        (sum, meal) => sum + meal.planned,
        0
    );
    const todayMealChart = todayMealStats.map(meal => `
        <div class="chart-col">
            <div class="chart-bar" style="height:${meal.plannedBarWidth}%"></div>
            <strong>${meal.planned}</strong>
            <small>${meal.label}</small>
        </div>
    `).join('');

    // Join request approvals.
    const approvalItems = [
        ...pendingRequests.map((request, index) => ({
            timestamp: request[3],
            html: `
                <div class="rowline">
                    <div>
                        <strong>New join request</strong>
                        <div class="subtle">${esc(request[0])} · ${esc(request[1])}</div>
                    </div>
                    <div class="actions">
                        ${button('Approve', `approve-request-${index}`, 'small')}
                        ${button('Reject', `reject-request-${index}`, 'small outline')}
                    </div>
                </div>
            `
        })),
        ...pendingRentPayments.map(payment => ({
            timestamp: payment[7],
            html: `
                <div class="rowline">
                    <div>
                        <strong>Rent payment</strong>
                        <div class="subtle">
                            ${esc(payment[0])} · ${money(payment[2])} · ${esc(payment[3])} · ${esc(payment[1])}
                        </div>
                    </div>
                    <div class="actions">
                        ${button('Approve', `approve-payment-${payment[6]}`, 'small')}
                        ${button('Reject', `reject-payment-${payment[6]}`, 'small outline')}
                    </div>
                </div>
            `
        })),
        ...pendingBillPayments.map(payment => ({
            timestamp: payment[8],
            html: `
                <div class="rowline">
                    <div>
                        <strong>Shared bill payment</strong>
                        <div class="subtle">
                            ${esc(payment[0])} · ${money(payment[3])} · ${esc(payment[4])} · ${esc(payment[2])}
                            <br>Reference: ${esc(payment[5])}
                        </div>
                    </div>
                    <div class="actions">
                        ${button('Approve', `approve-expense-payment-${payment[7]}`, 'small')}
                        ${button('Reject', `reject-expense-payment-${payment[7]}`, 'small outline')}
                    </div>
                </div>
            `
        }))
    ].sort((a, b) => {
        const getTime = item => {
            if (!item.timestamp) return 0;
            const time = parseApiTimestamp(item.timestamp).getTime();
            return Number.isFinite(time) ? time : 0;
        };
        return getTime(b) - getTime(a);
    });

    const approvalRows = approvalItems.length
        ? renderLimitedItems(approvalItems, 'dashboard-approvals', item => item.html)
        : '<div class="empty">No pending approvals.</div>';

    const activityRows = (recentActivities || []).length
        ? renderLimitedItems(recentActivities, 'dashboard-activity', activity => {
        const elapsed = Math.max(0, Date.now() - activity.date.getTime());
        let timeLabel;
        if (elapsed < 60 * 1000) {
            timeLabel = 'Just now';
        } else if (elapsed < 60 * 60 * 1000) {
            timeLabel = `${Math.floor(elapsed / (60 * 1000))}m ago`;
        } else if (elapsed < 24 * 60 * 60 * 1000) {
            timeLabel = `${Math.floor(elapsed / (60 * 60 * 1000))}h ago`;
        } else {
            timeLabel = activity.date.toLocaleDateString('en-GB', {
                day: '2-digit', month: 'short', year: 'numeric'
            });
        }

        return `
            <div class="rowline">
                <div>
                    <strong>${esc(activity.title)}</strong>
                    <div class="subtle">${esc(activity.detail)}</div>
                </div>
                <small class="subtle">${esc(timeLabel)}</small>
            </div>
        `;
        })
        : '<div class="empty">No recent database activity has been recorded yet.</div>';

    return shell(
        'Dashboard',
        `
        <div class="grid dashboard-member-summary">
            <div class="card">
                <div class="stat-label">Members</div>
                <div class="stat-value">${state.activeMembers || 0}</div>
            </div>
        </div>

        ${dashboardFinanceOverview('summary')}

        <div class="grid dashboard-operations-grid">
            <section class="card">
                <div class="topline">
                    <h2>Meal planning overview</h2>
                    ${pill('Tomorrow · ' + tomorrowLabel)}
                </div>
                <p class="subtle">
                    Number of active students who selected each meal for tomorrow.
                </p>
                <div class="chart">
                    ${planChart}
                </div>
                <p class="subtle">
                    ${tomorrowPlans.length} active student meal plans loaded · ${activeMemberCount} active members.
                </p>
            </section>

            <section class="card">
                <div class="topline">
                    <h2>Today's meal plan</h2>
                    ${pill('Today · ' + todayLabel)}
                </div>
                <p class="subtle">
                    Number of active students who selected each meal for today.
                </p>
                <div class="rowline">
                    <span class="subtle">Total meals on</span>
                    <strong style="font-size:20px">${totalMealsOnToday}</strong>
                </div>
                <div class="chart">
                    ${todayMealChart}
                </div>
                <p class="subtle">
                    Counts are based on saved selections from ${activeMemberCount} active members.
                </p>
            </section>
        </div>

        <div class="grid dashboard-operations-grid">
            <section class="card">
                <div class="topline">
                    <h2>Recent activity</h2>
                </div>
                ${activityRows || '<div class="empty">No recent database activity has been recorded yet.</div>'}
            </section>

            <section class="card">
                <div class="topline">
                    <h2>Needs your approval</h2>
                </div>
                ${approvalRows || '<div class="empty">No pending approvals.</div>'}
                <p class="subtle">
                    Join requests, rent payments and shared bill payments awaiting your review.
                </p>
            </section>

        </div>


        ${dashboardFinanceOverview('comparisons')}
        `
    );
}
function manageMess() {
    const messDirectory = state.messes.length ? `
        <section class="card" style="margin-bottom:14px">
            <h2>Your messes</h2>
            <p class="subtle">Each mess has its own members, finances, menus, staff, reports and activity. Select a mess to manage its data.</p>
            <div class="grid two">
                ${state.messes.map(mess => {
                    const selected = Number(mess.id) === Number(state.messDbId);
                    return `
                        <div class="card" style="border:1px solid ${selected ? '#238365' : '#e1e9e6'}">
                            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px">
                                <h3 style="margin:0">${esc(mess.name)}</h3>
                                ${selected ? pill('Active mess','green') : ''}
                            </div>
                            <p class="subtle" style="margin:8px 0 4px">Mess ID: <strong>${esc(mess.mess_code)}</strong></p>
                            <p class="subtle" style="margin:4px 0">Members: ${Number(mess.active_members || 0)} / ${Number(mess.capacity || 0)}</p>
                            <p class="subtle" style="margin:4px 0">${esc(mess.address || 'Address not provided')}</p>
                            ${selected ? '' : button('Switch to this mess', `switch-mess-${Number(mess.id)}`, 'small outline')}
                        </div>
                    `;
                }).join('')}
            </div>
        </section>
    ` : '';

    const createMessCard = `
        <section class="card" style="margin-top:14px">
            <h2>${state.messDbId ? 'Create another mess' : 'Create your first mess'}</h2>
            <p class="subtle">Create a completely separate mess under this manager account. It will receive its own Mess ID and independent data.</p>
            <form id="messForm">
                <div class="field"><label>Mess name</label><input name="name" maxlength="150" required placeholder="Example: Green Valley Mess"></div>
                <div class="field"><label>Address</label><input name="address" maxlength="255" placeholder="Mess address"></div>
                <input name="latitude" type="hidden">
                <input name="longitude" type="hidden">
                <div class="location-picker-actions">
                    <button class="btn outline" type="button" data-action="choose-mess-location" data-form-id="messForm">Choose location on map</button>
                    <button class="btn outline" type="button" data-action="capture-mess-location" data-form-id="messForm">Use my current location</button>
                </div>
                <p class="subtle">Search for the area or place, then pin the exact mess location. You can create the mess from anywhere.</p>
                <div class="field"><label>Total seats / capacity</label><input name="capacity" type="number" min="1" step="1" value="50" required></div>
                <button class="btn" type="submit">Create mess</button>
            </form>
        </section>
    `;

    if (!state.messDbId) {
        return shell('Manage mess', `${messDirectory}${createMessCard}`);
    }

    const capacity = Number(state.messCapacity || 1);
    const activeMembers = Number(state.activeMembers || 0);
    const availableSeats = Math.max(0, capacity - activeMembers);
    const blockRows = messBlocks.map(block => `<tr><td>${esc(block.floor_name || '—')}</td><td>${esc(block.name)}</td></tr>`).join('');
    const floorRows = messFloors.map(floor => `<tr><td>${esc(floor.name)}</td><td>${messBlocks.filter(block => Number(block.floor_id) === Number(floor.id)).length}</td></tr>`).join('');
    const floorOptions = messFloors.map(floor => `<option value="${Number(floor.id)}">${esc(floor.name)}</option>`).join('');

    return shell('Manage mess', `
        <div class="grid two">
            <section class="card">
                <h2>Edit mess information</h2>
                <p class="subtle">Update your mess name, address, location coordinates or total seat capacity. Your Mess ID will remain unchanged.</p>
                <form id="messSettingsForm">
                    <div class="field"><label>Mess name</label><input name="name" type="text" maxlength="150" value="${esc(state.mess)}" required></div>
                    <div class="field"><label>Address / area</label><input name="address" type="text" maxlength="255" value="${esc(state.messAddress || '')}" placeholder="Example: Bashundhara R/A, Dhaka"></div>
                    <div class="field"><label>Mess latitude</label><input name="latitude" type="number" min="-90" max="90" step="any" value="${esc(state.messLatitude ?? '')}" placeholder="Example: 23.7806"></div>
                    <div class="field"><label>Mess longitude</label><input name="longitude" type="number" min="-180" max="180" step="any" value="${esc(state.messLongitude ?? '')}" placeholder="Example: 90.4074"></div>
                    <div class="location-picker-actions">
                        <button class="btn outline" type="button" data-action="choose-mess-location" data-form-id="messSettingsForm">Choose location on map</button>
                        <button class="btn outline" type="button" data-action="capture-mess-location" data-form-id="messSettingsForm">Use my current location</button>
                    </div>
                    <p class="subtle">Search for the address or move the map pin to the exact mess entrance. You can set the location while sitting anywhere.</p>
                    <div class="field"><label>Mess ID (cannot be changed)</label><input type="text" value="${esc(state.messId)}" readonly></div>
                    <div class="field"><label>Total seats / capacity</label><input name="capacity" type="number" min="${Math.max(1, activeMembers)}" step="1" value="${capacity}" required><small class="subtle">Capacity cannot be lower than the ${activeMembers} currently active members.</small></div>
                    <button class="btn" type="submit">Save mess changes</button>
                </form>
            </section>
            <section class="card">
                <h2>Seat overview</h2>
                <div class="grid stats" style="grid-template-columns:repeat(2,1fr)">
                    <div class="card"><div class="stat-label">Total seats</div><div class="stat-value">${capacity}</div></div>
                    <div class="card"><div class="stat-label">Active members</div><div class="stat-value">${activeMembers}</div></div>
                </div>
                <div class="rowline"><span class="subtle">Available seats</span><strong>${availableSeats}</strong></div>
                <div class="bar" style="margin:14px 0"><span style="width:${capacity > 0 ? Math.min(100, Math.round((activeMembers / capacity) * 100)) : 0}%"></span></div>
                <p class="subtle">Changing the capacity does not remove existing students. You cannot set a capacity lower than the number of active members.</p>
            </section>
        </div>
        <section class="card" style="margin-top:14px">
            <h2>Floor and block setup</h2>
            <p class="subtle">Create floors first, then add blocks inside each floor. Assign students to a floor and block from the Members page.</p>
            <div class="grid two" style="align-items:start">
                <div>
                    <h3>Create floor</h3>
                    <form id="floorForm">
                        <div class="field"><label>Floor name</label><input name="name" maxlength="60" placeholder="Example: 2nd Floor" required></div>
                        <button class="btn" type="submit">Add floor</button>
                    </form>
                    <h3 style="margin-top:22px">Existing floors</h3>
                    <div class="table-wrap"><table><thead><tr><th>Floor</th><th>Blocks</th></tr></thead><tbody>${floorRows || '<tr><td colspan="2">No floors created yet.</td></tr>'}</tbody></table></div>
                </div>
                <div>
                    <h3>Add block to a floor</h3>
                    <form id="blockForm">
                        <div class="field"><label>Floor</label><select name="floor_id" required ${messFloors.length ? '' : 'disabled'}><option value="">Select a floor</option>${floorOptions}</select></div>
                        <div class="field"><label>Block name</label><input name="name" maxlength="60" placeholder="Example: Block A" required></div>
                        <button class="btn" type="submit" ${messFloors.length ? '' : 'disabled'}>Add block</button>
                    </form>
                    <h3 style="margin-top:22px">Existing blocks</h3>
                    <div class="table-wrap"><table><thead><tr><th>Floor</th><th>Block</th></tr></thead><tbody>${blockRows || '<tr><td colspan="2">No blocks created yet.</td></tr>'}</tbody></table></div>
                </div>
            </div>
        </section>
        ${messDirectory}
        ${createMessCard}
    `);
}
function members() {
    const memberList = state.members || [];
    let selected = memberList.find(
        member => Number(member[5]) === Number(state.selectedMemberId)
    ) || memberList[0] || null;

    if (selected) {
        state.selectedMemberId = Number(selected[5]);
        if (locationEditMemberId !== Number(selected[5])) {
            locationEditMemberId = Number(selected[5]);
            locationEditBlockId = selected[10] || '';
            locationEditFloorId = selected[12] || '';
        }
    }

    function memberDate(value) {
        if (!value) return 'Not available';
        const date = new Date(String(value).replace(' ', 'T'));
        if (Number.isNaN(date.getTime())) return esc(value);
        return date.toLocaleDateString('en-GB', {
            day: '2-digit', month: 'short', year: 'numeric'
        });
    }

    const rows = renderLimitedTableRows(
        memberList,
        'members-table',
        member => `
            <tr>
                <td><strong>${esc(member[0])}</strong></td>
                <td>${esc(member[1])}</td>
                <td>${esc(member[2])}</td>
                <td>${esc(member[11] ? (member[11] + (member[13] ? ' · ' + member[13] : '')) : 'Not assigned')}</td>
                <td>${money(member[3])}</td>
                <td>${pill(member[4], member[4] === 'Active' ? 'green' : 'amber')}</td>
                <td>
                    <div class="actions">
                        ${button(
                            Number(member[5]) === Number(state.selectedMemberId) ? 'Selected' : 'Details',
                            `select-member-${Number(member[5])}`,
                            'small outline'
                        )}
                        ${button('Edit rent', `edit-rent-${memberList.indexOf(member)}`, 'small outline')}
                        ${member[4] === 'Active'
                            ? button('Remove', `remove-member-${memberList.indexOf(member)}`, 'small danger')
                            : ''}
                    </div>
                </td>
            </tr>
        `,
        7,
        '<tr><td colspan="7" style="text-align:center">No members found.</td></tr>'
    );

    const details = selected
        ? `
            <div class="topline">
                <h2>${esc(selected[0])}</h2>
                ${pill(selected[4], selected[4] === 'Active' ? 'green' : 'amber')}
            </div>
            <div class="rowline"><span class="subtle">Student / Login ID</span><strong>${esc(selected[1])}</strong></div>
            <div class="rowline"><span class="subtle">Email</span><strong>${esc(selected[6] || 'Not provided')}</strong></div>
            <div class="rowline"><span class="subtle">Phone</span><strong>${esc(selected[7] || 'Not provided')}</strong></div>
            <div class="rowline"><span class="subtle">Current room</span><strong>${esc(selected[2])}</strong></div>
            <div class="rowline"><span class="subtle">Block / floor</span><strong>${esc(selected[11] ? (selected[11] + (selected[13] ? ' · ' + selected[13] : '')) : 'Not assigned')}</strong></div>
            <div class="rowline"><span class="subtle">Monthly rent</span><strong>${money(selected[3])}</strong></div>
            <div class="rowline"><span class="subtle">Joined / added</span><strong>${memberDate(selected[8])}</strong></div>
            ${selected[4] === 'Active' ? `
                <hr style="border:0;border-top:1px solid #e4ebe7;margin:16px 0">
                <h3>Assign or update room number</h3>
                <form id="roomForm">
                    <input type="hidden" name="membership_id" value="${Number(selected[5])}">
                    <div class="field">
                        <label>Room number</label>
                        <input name="room_label" type="text" maxlength="30"
                            value="${esc(selected[2] === '—' ? '' : selected[2])}"
                            placeholder="Example: A-203">
                    </div>
                    <button class="btn" type="submit">Save room number</button>
                    <p class="subtle">Leave the field empty to remove the assigned room number.</p>
                </form>
            ` : '<p class="subtle">Room assignment can be changed only for an active member.</p>'}
            ${selected[4] === 'Active' ? `
                <hr style="border:0;border-top:1px solid #e4ebe7;margin:16px 0">
                <h3>Assign block and floor</h3>
                <form id="locationForm">
                    <input type="hidden" name="membership_id" value="${Number(selected[5])}">
                    <div class="field"><label>Floor (optional)</label>
                        <select id="memberLocationFloor" name="floor_id">
                            <option value="">Not assigned</option>
                            ${messFloors.map(floor => `<option value="${Number(floor.id)}" ${Number(locationEditFloorId) === Number(floor.id) ? 'selected' : ''}>${esc(floor.name)}</option>`).join('')}
                        </select>
                    </div>
                    <div class="field"><label>Block (optional)</label>
                        <select id="memberLocationBlock" name="block_id" ${locationEditFloorId ? '' : 'disabled'}>
                            <option value="">Not assigned</option>${blockOptionsForFloor(locationEditFloorId, locationEditBlockId)}
                        </select>
                    </div>
                    <button class="btn" type="submit">Save block / floor</button>
                    <p class="subtle">Select a floor first, then optionally choose a block inside it. Leave both fields unassigned to remove the location.</p>
                </form>
            ` : ''}
            ${state.editingRentMemberId === Number(selected[5]) ? `
                <hr style="border:0;border-top:1px solid #e4ebe7;margin:16px 0">
                <h3>Update monthly rent</h3>
                <form id="rentForm">
                    <input type="hidden" name="membership_id" value="${Number(selected[5])}">
                    <div class="field">
                        <label>Monthly rent (৳)</label>
                        <input name="monthly_rent" type="number" min="0" step="0.01"
                            value="${Number(selected[3] || 0)}" required>
                    </div>
                    <div class="actions">
                        <button class="btn" type="submit">Save rent</button>
                        <button class="btn outline" type="button" data-action="cancel-edit-rent">Cancel</button>
                    </div>
                </form>
            ` : ''}
            ${state.confirmRemoveMemberId === Number(selected[5]) ? `
                <div class="inline-confirm" role="group" aria-label="Confirm member removal">
                    <p>Remove <strong>${esc(selected[0])}</strong> from this mess? Their history will be retained.</p>
                    <div class="actions">
                        <button class="btn danger" type="button" data-action="confirm-remove-member-${Number(selected[5])}">Confirm remove</button>
                        <button class="btn outline" type="button" data-action="cancel-remove-member">Cancel</button>
                    </div>
                </div>
            ` : ''}
        `
        : '<div class="empty">Select a student to view their details.</div>';

    const requestRows = state.requests.map((request, index) => `
        <div class="rowline">
            <span>${esc(request[0])} · ${esc(request[1])}</span>
            <div class="actions">
                ${button('Approve', `approve-request-${index}`, 'small')}
                ${button('Reject', `reject-request-${index}`, 'small outline')}
            </div>
        </div>
    `);
    const requests = state.requests.length
        ? renderLimitedItems(requestRows, 'members-join-requests', item => item)
        : '<div class="empty">No pending requests.</div>';


    return shell('Members', `
        <section class="card">
            <div class="topline">
                <h2>All members · ${memberList.length}</h2>
                ${pill(`Join requests · ${state.requests.length}`, 'amber')}
            </div>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Name</th><th>Student ID</th><th>Room</th><th>Block / Floor</th>
                            <th>Monthly rent</th><th>Status</th><th>Action</th>
                        </tr>
                    </thead>
                    <tbody>${rows}</tbody>
                </table>
            </div>
            <p class="subtle">Select Details to view the student's contact and membership information. Room numbers and rent can be managed by the manager.</p>
        </section>

        <div class="grid two" style="margin-top:14px">
            <section class="card">
                <h2>Student details</h2>
                ${details}
            </section>
            <section class="card">
                <h2>Pending join requests</h2>
                ${requests}
            </section>
        </div>
    `);
}

function rents() {
    const currentMonth = getBangladeshMonthString();
    const currentMonthPayments = (state.payments || []).filter(payment =>
        String(payment[1] || '').slice(0, 7) === currentMonth
    );

    const pending = currentMonthPayments.filter(
        payment => payment[5] === 'Submitted'
    );

    const collected = currentMonthPayments
        .filter(payment => payment[5] === 'Approved')
        .reduce((sum, payment) => sum + payment[2], 0);

    // Match rent payments to active students using their membership IDs.
    // Submitted payments count toward the amount already submitted, but remain
    // visible in Payment submissions until the manager approves or rejects them.
    const paymentsByMember = new Map();
    currentMonthPayments.forEach(payment => {
        const membershipId = Number(payment[9]);
        if (!Number.isFinite(membershipId) || membershipId <= 0) return;

        const totals = paymentsByMember.get(membershipId) || {
            approved: 0,
            submitted: 0
        };
        if (payment[5] === 'Approved') {
            totals.approved += Number(payment[2]) || 0;
        } else if (payment[5] === 'Submitted') {
            totals.submitted += Number(payment[2]) || 0;
        }
        paymentsByMember.set(membershipId, totals);
    });

    const dueRents = (state.members || [])
        .filter(member => member[4] === 'Active')
        .map(member => {
            const membershipId = Number(member[5]);
            const monthlyRent = Math.max(0, Number(member[3]) || 0);
            const totals = paymentsByMember.get(membershipId) || {
                approved: 0,
                submitted: 0
            };
            const due = Math.max(0, monthlyRent - totals.approved - totals.submitted);

            return {
                name: member[0],
                loginId: member[1],
                monthlyRent,
                approved: totals.approved,
                submitted: totals.submitted,
                due
            };
        })
        .filter(member => member.monthlyRent > 0 && member.due > 0)
        .sort((a, b) => b.due - a.due || a.name.localeCompare(b.name));

    const totalDue = dueRents.reduce((sum, member) => sum + member.due, 0);

    const dueRentRows = renderLimitedTableRows(
        dueRents,
        'rent-due-current-month',
        member => `
            <tr>
                <td>${esc(member.name)}</td>
                <td>${esc(member.loginId)}</td>
                <td>${money(member.monthlyRent)}</td>
                <td>${money(member.approved)}</td>
                <td>${money(member.submitted)}</td>
                <td><strong>${money(member.due)}</strong></td>
            </tr>
        `,
        6,
        '<tr><td colspan="6">No outstanding rents for this month.</td></tr>'
    );

    const paymentRows = renderLimitedTableRows(
        currentMonthPayments,
        'rent-payment-current-month',
        p => `
            <tr>
                <td>${esc(p[0])}</td>
                <td>${money(p[2])}</td>
                <td>${esc(p[3])}</td>
                <td>${esc(p[4])}</td>
                <td>
                    ${pill(
                        p[5],
                        p[5] === 'Approved' ? 'green' : p[5] === 'Rejected' ? 'red' : 'amber'
                    )}
                </td>
                <td>
                    ${p[5] === 'Submitted'
                        ? `<div class="actions">
                            ${button('Approve', `approve-payment-${p[6]}`, 'small')}
                            ${button('Reject', `reject-payment-${p[6]}`, 'small outline')}
                        </div>`
                        : '—'}
                </td>
            </tr>
        `,
        6,
        '<tr><td colspan="6">No rent payment submissions for this month.</td></tr>'
    );

    return shell(
        'Rent & payments',
        `
        <div class="grid stats" style="grid-template-columns:repeat(3,1fr)">
            <div class="card">
                <div class="stat-label">Awaiting approval</div>
                <div class="stat-value">${pending.length}</div>
            </div>

            <div class="card">
                <div class="stat-label">Approved this month</div>
                <div class="stat-value">${money(collected)}</div>
            </div>

            <div class="card">
                <div class="stat-label">Total rent due</div>
                <div class="stat-value">${money(totalDue)}</div>
            </div>
        </div>

        <section class="card">
            <div class="topline">
                <h2>Due rents</h2>
                ${pill(currentMonth, 'amber')}
            </div>
            <p class="subtle">
                Active students with an outstanding rent balance for this month.
                Payments awaiting approval are shown separately in the submission list.
            </p>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Login ID</th>
                            <th>Monthly rent</th>
                            <th>Approved</th>
                            <th>Awaiting approval</th>
                            <th>Due</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${dueRentRows}
                    </tbody>
                </table>
            </div>
        </section>

        <section class="card">
            <div class="topline">
                <h2>Current month payment submissions</h2>
                ${pill(currentMonth)}
            </div>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Amount</th>
                            <th>Method</th>
                            <th>Transaction ID</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${paymentRows}
                    </tbody>
                </table>
            </div>

            <p class="subtle">
                Only submissions for the current Bangladesh calendar month are shown.
                Managers can approve or reject submitted payments. Every decision is recorded.
            </p>
        </section>
        `
    );
}



function bills() {
    const currentMonth = getBangladeshMonthString();
    const currentExpenses = state.expenses.filter(expense => expense[2] === currentMonth);
    const currentTotal = currentExpenses.reduce((sum, expense) => sum + expense[1], 0);
    const billPayments = state.expensePayments || [];
    const currentMonthBillPayments = billPayments.filter(payment =>
        String(payment[2] || '').slice(0, 7) === currentMonth
    );

    const currentExpenseRows = renderLimitedTableRows(
        currentExpenses, 'shared-bill-current-month',
        expense => `<tr><td>${esc(expense[0])}</td><td>${money(expense[1])}</td><td>${esc(expense[7] || 'Whole mess')}</td><td>${expense[4]}</td></tr>`,
        4, '<tr><td colspan="4">No expenses yet.</td></tr>'
    );
    const billPaymentRows = renderLimitedTableRows(
        currentMonthBillPayments, 'shared-bill-payments',
        payment => `<tr>
            <td>${esc(payment[0])}</td><td>${esc(payment[1])}</td><td>${esc(payment[2])}</td>
            <td>${money(payment[3])}</td><td>${esc(payment[4])}</td><td>${esc(payment[5])}</td>
            <td>${pill(payment[6], payment[6] === 'Approved' ? 'green' : payment[6] === 'Rejected' ? 'red' : 'amber')}</td>
            <td>${payment[6] === 'Submitted' ? `<div class="actions">${button('Approve', `approve-expense-payment-${payment[7]}`, 'small')}${button('Reject', `reject-expense-payment-${payment[7]}`, 'small outline')}</div>` : '—'}</td>
        </tr>`,
        8, '<tr><td colspan="8">No shared bill payments yet.</td></tr>'
    );

    return shell('Shared bills', `
        <div class="grid two">
            <section class="card">
                <h2>Add shared expense</h2>
                <form id="expenseForm">
                    <div class="field"><label>Expense type</label><select name="type" required><option>Electricity</option><option>Gas</option><option>Bua / Cook</option><option>Internet</option><option>Other</option></select></div>
                    <div class="field"><label>Amount (৳)</label><input name="amount" type="number" min="0.01" step="0.01" required></div>
                    ${areaScopeFields('expense', expenseScopeType, expenseBlockId, expenseFloorId)}
                    <div class="field"><label>Bill month</label><input name="month" type="month" value="${currentMonth}" required></div>
                    <button class="btn">Add & distribute</button>
                </form>
                <p class="subtle">The bill is divided equally among active students in the selected area when created. For a block or floor bill, only students assigned to that area are charged; students without an assigned location are not included. Existing shares stay unchanged.</p>
            </section>
            <section class="card">
                <h2>Expense summary · ${currentMonth}</h2>
                <div class="stat-value">${money(currentTotal)}</div>
                <div class="table-wrap"><table>
                    <thead><tr><th>Expense</th><th>Total</th><th>Sharing area</th><th>Members</th></tr></thead>
                    <tbody>${currentExpenseRows}</tbody>
                </table></div>
            </section>
        </div>
        <section class="card" style="margin-top:14px">
            <h2>Shared Bill Payments</h2>
            <p class="subtle">Review combined electricity, gas, Bua and other bill payments.</p>
            <div class="table-wrap"><table>
                <thead><tr><th>Student</th><th>Student ID</th><th>Month</th><th>Amount</th><th>Method</th><th>Reference</th><th>Status</th><th>Action</th></tr></thead>
                <tbody>${billPaymentRows}</tbody>
            </table></div>
        </section>
    `);
}


function receiptScanner() {
    const draft = receiptScanDraft;
    const itemText = draft && Array.isArray(draft.items)
        ? draft.items.map(item => {
            const name = String(item.name || '').trim();
            const amount = Number(item.amount);
            return name ? `${name} — ${Number.isFinite(amount) ? money(amount) : 'amount not read'}` : '';
        }).filter(Boolean).join('\n')
        : '';
    const reviewSection = draft ? `
        <section class="card" style="margin-top:14px">
            <div class="topline">
                <div>
                    <h2>Review extracted receipt details</h2>
                    <p class="subtle">Check every value before saving. Correct any OCR mistakes.</p>
                </div>
                <span class="pill ${Number(draft.confidence || 0) >= 55 && draft.total_amount ? 'green' : 'amber'}">
                    OCR confidence: ${Number(draft.confidence || 0)}%
                </span>
            </div>
            ${receiptScanPreviewUrl ? `<img src="${receiptScanPreviewUrl}" alt="Uploaded receipt preview" style="display:block;max-width:100%;max-height:300px;object-fit:contain;border:1px solid #ddd;border-radius:10px;margin:10px 0">` : ''}
            ${draft.needs_review ? '<p class="subtle">Some fields may not have been read clearly. Please review the date, shop and total carefully.</p>' : ''}
            <form id="mealFoodExpenseForm">
                <div class="grid two">
                    <div class="field">
                        <label>Purchase date</label>
                        <input type="date" name="purchase_date" value="${esc(draft.purchase_date || getLocalDateString())}" required>
                    </div>
                    <div class="field">
                        <label>Shop / merchant</label>
                        <input type="text" name="merchant" maxlength="180" value="${esc(draft.merchant || '')}" placeholder="Enter shop name">
                    </div>
                    <div class="field">
                        <label>Total food cost (৳)</label>
                        <input type="number" name="amount" min="0.01" max="100000000" step="0.01" value="${draft.total_amount === null || draft.total_amount === undefined ? '' : esc(String(draft.total_amount))}" required>
                    </div>
                    <div class="field">
                        <label>Receipt file</label>
                        <input type="text" value="${esc(draft.receipt_filename || '')}" readonly>
                    </div>
                </div>
                <div class="field">
                    <label>Items and amounts (editable)</label>
                    <textarea name="items_text" rows="5" maxlength="8000" placeholder="Example: Rice — ৳140&#10;Eggs — ৳150">${esc(itemText)}</textarea>
                </div>
                <textarea name="ocr_text" hidden>${esc(draft.raw_text || '')}</textarea>
                <input type="hidden" name="receipt_filename" value="${esc(draft.receipt_filename || '')}">
                <div class="actions">
                    <button class="btn" type="submit">Confirm and save food cost</button>
                    <button class="btn outline" type="button" data-action="receipt-scan-clear">Discard scan</button>
                </div>
            </form>
            <details style="margin-top:12px">
                <summary>View original OCR text</summary>
                <pre style="white-space:pre-wrap;overflow-wrap:anywhere">${esc(draft.raw_text || 'No readable text was detected.')}</pre>
            </details>
        </section>
    ` : '';

    const currentMonth = getBangladeshMonthString();
    const currentMonthFoodExpenses = mealFoodExpenses.filter(expense =>
        getBangladeshMonthOf(expense.purchase_date) === currentMonth
    );
    const historyRows = renderLimitedTableRows(
        currentMonthFoodExpenses,
        'receipt-saved-food-expenses',
        expense => `
            <tr>
                <td>${esc(expense.purchase_date || '—')}</td>
                <td>${esc(expense.merchant || '—')}</td>
                <td>${esc(String(expense.items_text || '—').slice(0, 220))}</td>
                <td><strong>${money(expense.amount)}</strong></td>
                <td>${esc(expense.receipt_filename || '—')}</td>
            </tr>
        `,
        5,
        '<tr><td colspan="5" class="empty">No food purchases saved this month.</td></tr>',
        8
    );

    return shell('AI Receipt Scanner', `
        <section class="card">
            <h2>Scan a food purchase receipt</h2>
            <p class="subtle">
                Upload or take a photo of a grocery or ingredient receipt. SmartMess uses OCR in English and Bengali
                to suggest the shop, date, item details and total. Nothing is saved until you review and confirm it.
            </p>
            <form id="receiptScanForm">
                <div class="field">
                    <label>Receipt image (JPG, PNG or WEBP · max 5 MB)</label>
                    <input type="file" name="receipt_image" accept="image/jpeg,image/png,image/webp" capture="environment" required>
                </div>
                <button class="btn" type="submit">Scan receipt with AI</button>
            </form>
        </section>

        ${reviewSection}

        <section class="card" style="margin-top:14px">
            <h2>Saved food purchase records · ${currentMonth}</h2>
            <p class="subtle">These amounts are food costs for Meal Finance. They do not create student bill shares or change wallet balances. The uploaded image is processed for scanning; the extracted fields and OCR text are saved, not the original image.</p>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Purchase date</th><th>Shop</th><th>Items</th><th>Food cost</th><th>Receipt filename</th></tr></thead>
                    <tbody>${historyRows || '<tr><td colspan="5" class="empty">No food purchase receipts saved yet.</td></tr>'}</tbody>
                </table>
            </div>
        </section>
    `);
}

function dashboardFinanceOverview(section = 'all') {
    const currentMonth = getLocalDateString().slice(0, 7);
    const history = Array.isArray(messFinanceData.history)
        ? messFinanceData.history
        : [];
    const current = history.find(item => item.month === currentMonth) || {
        month: currentMonth,
        rent_collected: 0,
        shared_bills_total: 0,
        shared_bills_collected: 0,
        meal_charges_collected: 0,
        served_meals: 0,
        meal_food_costs: 0,
        meal_food_receipts: 0
    };
    const [year, monthNumber] = currentMonth.split('-').map(Number);
    const previousMonth = new Date(year, monthNumber - 2, 1);
    const previousKey = `${previousMonth.getFullYear()}-${String(previousMonth.getMonth() + 1).padStart(2, '0')}`;
    const labelMonth = month => {
        const [y, m] = month.split('-').map(Number);
        return new Date(y, m - 1, 1).toLocaleDateString('en-GB', {
            month: 'long',
            year: 'numeric'
        });
    };
    const changeLabel = (value, previousValue) => {
        const difference = Number(value || 0) - Number(previousValue || 0);
        if (difference > 0) return `${money(difference)} higher`;
        if (difference < 0) return `${money(Math.abs(difference))} lower`;
        return 'No change';
    };
    const previous = history.find(item => item.month === previousKey) || {
        rent_collected: 0,
        shared_bills_total: 0,
        shared_bills_collected: 0,
        meal_charges_collected: 0,
        meal_food_costs: 0
    };

    const historyRows = [...history]
        .sort((a, b) => String(b.month || '').localeCompare(String(a.month || '')))
        .map(item => `
        <tr>
            <td><strong>${esc(labelMonth(item.month))}</strong></td>
            <td>${money(item.rent_collected)}</td>
            <td>${money(item.shared_bills_total)}</td>
            <td>${money(item.shared_bills_collected)}</td>
            <td>${money(item.meal_charges_collected)}</td>
            <td>${money(item.meal_food_costs || 0)}</td>
            <td>${Number(item.served_meals || 0)}</td>
        </tr>
    `).join('');

    const summary = `        <div class="subtle dashboard-finance-period">Current-month finance · ${esc(labelMonth(currentMonth))}</div>
        <div class="grid dashboard-finance-stats" style="margin-top:14px">
            <div class="card">
                <div class="stat-label">Rent collected · Manager account</div>
                <div class="stat-value">${money(current.rent_collected)}</div>
                <div class="subtle">Approved rent payments only</div>
            </div>
            <div class="card">
                <div class="stat-label">Shared bills · Recorded</div>
                <div class="stat-value">${money(current.shared_bills_total)}</div>
                <div class="subtle">Bills posted in Shared Bills</div>
            </div>
            <div class="card">
                <div class="stat-label">Shared bills · Collected</div>
                <div class="stat-value">${money(current.shared_bills_collected)}</div>
                <div class="subtle">Approved student bill payments</div>
            </div>
            <div class="card">
                <div class="stat-label">Meal Finance · Meal charges</div>
                <div class="stat-value">${money(current.meal_charges_collected)}</div>
                <div class="subtle">${Number(current.served_meals || 0)} confirmed meals charged to student wallets</div>
            </div>
            <div class="card">
                <div class="stat-label">Meal Finance · Food costs</div>
                <div class="stat-value">${money(current.meal_food_costs || 0)}</div>
                <div class="subtle">${Number(current.meal_food_receipts || 0)} scanned purchase receipts</div>
            </div>
        </div>

`;
    const comparisons = `
        <div class="grid dashboard-finance-comparisons">
<section class="card">
            <h2>Compared with ${esc(labelMonth(previousKey))}</h2>
            <div class="grid two" style="margin-top:10px">
                <div>
                    <div class="stat-label">Rent collected</div>
                    <strong>${changeLabel(current.rent_collected, previous.rent_collected)}</strong>
                </div>
                <div>
                    <div class="stat-label">Shared bills recorded</div>
                    <strong>${changeLabel(current.shared_bills_total, previous.shared_bills_total)}</strong>
                </div>
                <div>
                    <div class="stat-label">Shared bill payments collected</div>
                    <strong>${changeLabel(current.shared_bills_collected, previous.shared_bills_collected)}</strong>
                </div>
                <div>
                    <div class="stat-label">Meal charges collected</div>
                    <strong>${changeLabel(current.meal_charges_collected, previous.meal_charges_collected)}</strong>
                </div>
                <div>
                    <div class="stat-label">Food purchase costs</div>
                    <strong>${changeLabel(current.meal_food_costs || 0, previous.meal_food_costs || 0)}</strong>
                </div>
            </div>
        </section>

        <section class="card">
            <h2>Monthly comparison · Last 6 months</h2>
            <div class="table-wrap"><table>
                <thead>
                    <tr>
                        <th>Month</th>
                        <th>Rent collected</th>
                        <th>Shared bills recorded</th>
                        <th>Shared bills collected</th>
                        <th>Meal charges</th>
                        <th>Food purchase costs</th>
                        <th>Meals served</th>
                    </tr>
                </thead>
                <tbody>${historyRows || '<tr><td colspan="7">No monthly finance records found.</td></tr>'}</tbody>
            </table></div>
        </section>
        </div>
        <p class="subtle" style="margin-top:10px">
            Rent is shown separately as money collected for the manager's account.
            Shared bill totals and collections come from Shared Bills.
            Meal charges include only confirmed served reservations charged through Meal Finance;
            wallet top-ups are not counted as meal collections.
        </p>`;
    if (section === 'summary') return summary;
    if (section === 'comparisons') return comparisons;
    return summary + comparisons;
}

function menuWeekday(dateValue) {
    const date = new Date(`${dateValue}T12:00:00`);
    return Number.isNaN(date.getTime()) ? new Date().getDay() : date.getDay();
}

function meals() {
    const dateMenu = savedMenus.find(menu => menu.menu_date === menuDate);
    const selectedWeekday = menuWeekday(menuDate);
    const selectedTemplate = weeklyMenuTemplates.find(
        template => Number(template.weekday) === selectedWeekday
    );
    const selectedMenu = dateMenu || selectedTemplate || {};
    const templateForEditor = weeklyMenuTemplates.find(
        template => Number(template.weekday) === Number(selectedTemplateDay)
    ) || {};

    const dailyMenuNotice = dateMenu
        ? '<p class="subtle" style="margin:0 0 12px">This date has its own menu. Saving changes here will affect only this date.</p>'
        : selectedTemplate
            ? `<div class="notice" style="margin-bottom:12px">Showing the regular ${WEEKDAY_LABELS[selectedWeekday]} menu. Edit it below and save to create a one-date change without modifying the weekly template.</div>`
            : `<p class="subtle" style="margin:0 0 12px">No menu is saved for this date and no weekly template exists for ${WEEKDAY_LABELS[selectedWeekday]} yet.</p>`;

    const weeklyRows = WEEKDAY_LABELS.map((day, weekday) => {
        const template = weeklyMenuTemplates.find(
            item => Number(item.weekday) === weekday
        );
        return `
            <tr>
                <td><strong>${day}</strong></td>
                <td>${esc(template?.breakfast || '—')}</td>
                <td>${esc(template?.lunch || '—')}</td>
                <td>${esc(template?.dinner || '—')}</td>
            </tr>
        `;
    }).join('');

    const currentMonth = getBangladeshMonthString();
    const currentMonthMenus = savedMenus.filter(menu =>
        getBangladeshMonthOf(menu.menu_date) === currentMonth
    );
    const historyRows = renderLimitedTableRows(
        currentMonthMenus,
        'saved-menu-history',
        menu => `
            <tr>
                <td>${esc(menu.menu_date)}</td>
                <td>${esc(menu.breakfast || '—')}</td>
                <td>${esc(menu.lunch || '—')}</td>
                <td>${esc(menu.dinner || '—')}</td>
            </tr>
        `,
        4,
        '<tr><td colspan="4">No daily menus saved this month.</td></tr>'
    );

    const reservedStudents = mealServingRoster.filter(item =>
        String(item.status || '').toLowerCase() === 'reserved'
    );
    const servingRows = mealServingRoster.map(item => {
        const status = String(item.status || '').toLowerCase();
        const canSelect = status === 'reserved' && !mealServingConfirmation;
        const checkbox = canSelect
            ? `<input type="checkbox" name="served_members" value="${Number(item.membership_id)}" checked aria-label="Mark ${esc(item.full_name)} as served">`
            : '—';
        const statusLabel = status === 'charged'
            ? pill('Charged', 'green')
            : status === 'released'
                ? pill('Not served · Released', 'yellow')
                : pill('Reserved', 'blue');
        return `
            <tr>
                <td>${checkbox}</td>
                <td><strong>${esc(item.full_name)}</strong><div class="subtle">${esc(item.login_id || '')}</div></td>
                <td>${esc(item.room_label || '—')}</td>
                <td>${money(item.price || 0)}</td>
                <td>${statusLabel}</td>
            </tr>
        `;
    }).join('');

    const servingConfirmed = Boolean(mealServingConfirmation);
    const servingIsFuture = mealServingDate > getLocalDateString();
    const servingStatus = servingConfirmed
        ? `<div class="notice">Serving confirmed. ${Number(mealServingConfirmation.served_count || 0)} student(s) marked served. This meal cannot be confirmed again.</div>`
        : servingIsFuture
            ? '<p class="subtle">Serving can be confirmed on or after the selected meal date.</p>'
            : reservedStudents.length
                ? `
                    <form id="mealServingConfirmForm">
                        <input type="hidden" name="meal_date" value="${esc(mealServingDate)}">
                        <input type="hidden" name="meal_type" value="${esc(mealServingType)}">
                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr><th>Served?</th><th>Student</th><th>Room</th><th>Reserved charge</th><th>Status</th></tr>
                                </thead>
                                <tbody>${servingRows}</tbody>
                            </table>
                        </div>
                        <p class="subtle">All reserved students are checked by default. Uncheck anyone who did not receive this meal. Their reserved amount will be released instead of charged.</p>
                        <button class="btn" type="submit">Confirm meal servings and deduct charges</button>
                    </form>
                `
                : `<p class="subtle">${mealServingRoster.length ? 'There are no pending reserved students for this meal.' : 'No meal reservations loaded yet. Select a date and meal, then load the student list.'}</p>`;

    return shell('Meals & menu', `
        <div class="grid stats">
            <div class="card">
                <div class="stat-label">Saved daily menus</div>
                <div class="stat-value">${currentMonthMenus.length}</div>
            </div>
            <div class="card">
                <div class="stat-label">Weekly templates</div>
                <div class="stat-value">${weeklyMenuTemplates.length} / 7</div>
            </div>
            <div class="card">
                <div class="stat-label">Selected date</div>
                <div class="stat-value" style="font-size:20px">${esc(menuDate)}</div>
            </div>
        </div>

        <div class="grid two">
            <section class="card">
                <h2>Daily menu</h2>
                <form id="menuForm">
                    <div class="field">
                        <label>Menu date</label>
                        <input type="date" id="menuDate" name="menu_date" value="${esc(menuDate)}" required>
                    </div>
                    ${dailyMenuNotice}
                    <div class="field">
                        <label>Breakfast · 07:00 – 09:00</label>
                        <textarea name="breakfast" rows="2" placeholder="Example: Paratha, Egg, Tea">${esc(selectedMenu.breakfast || '')}</textarea>
                    </div>
                    <div class="field">
                        <label>Lunch · 12:30 – 14:00</label>
                        <textarea name="lunch" rows="2" placeholder="Example: Rice, Chicken Curry, Dal">${esc(selectedMenu.lunch || '')}</textarea>
                    </div>
                    <div class="field">
                        <label>Dinner · 19:00 – 21:00</label>
                        <textarea name="dinner" rows="2" placeholder="Example: Roti, Vegetable, Egg">${esc(selectedMenu.dinner || '')}</textarea>
                    </div>
                    <button class="btn" type="submit">Save menu for this date</button>
                    <p class="subtle" style="margin:10px 0 0">A date-specific menu overrides the weekly template for that date only.</p>
                </form>
            </section>

            <section class="card">
                <h2>Saved daily menu history · ${currentMonth}</h2>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Date</th><th>Breakfast</th><th>Lunch</th><th>Dinner</th></tr></thead>
                        <tbody>${historyRows}</tbody>
                    </table>
                </div>
                <p class="subtle">This history shows date-specific menus saved during the current month. Weekly templates are listed separately below.</p>
            </section>
        </div>

        <section class="card" style="margin-top:14px">
            <h2>Weekly menu templates</h2>
            <p class="subtle">Save a regular breakfast, lunch and dinner for each weekday. These meals appear automatically for dates without a separate daily menu.</p>
            <div class="grid two" style="align-items:start">
                <form id="weeklyMenuForm">
                    <div class="field">
                        <label>Weekday</label>
                        <select id="weeklyTemplateDay" name="weekday">
                            ${WEEKDAY_LABELS.map((day, weekday) => `<option value="${weekday}" ${weekday === Number(selectedTemplateDay) ? 'selected' : ''}>${day}</option>`).join('')}
                        </select>
                    </div>
                    <div class="field">
                        <label>Breakfast · 07:00 – 09:00</label>
                        <textarea name="breakfast" rows="2" placeholder="Regular breakfast for this weekday">${esc(templateForEditor.breakfast || '')}</textarea>
                    </div>
                    <div class="field">
                        <label>Lunch · 12:30 – 14:00</label>
                        <textarea name="lunch" rows="2" placeholder="Regular lunch for this weekday">${esc(templateForEditor.lunch || '')}</textarea>
                    </div>
                    <div class="field">
                        <label>Dinner · 19:00 – 21:00</label>
                        <textarea name="dinner" rows="2" placeholder="Regular dinner for this weekday">${esc(templateForEditor.dinner || '')}</textarea>
                    </div>
                    <button class="btn" type="submit">Save weekly template</button>
                </form>
                <div>
                    <h3 style="margin-top:0">Current weekly schedule</h3>
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>Day</th><th>Breakfast</th><th>Lunch</th><th>Dinner</th></tr></thead>
                            <tbody>${weeklyRows}</tbody>
                        </table>
                    </div>
                </div>
            </div>
        </section>

        <section class="card" style="margin-top:14px">
            <h2>Confirm meals served</h2>
            <p class="subtle">Load a meal's prepaid student reservations after serving. Keep checked only the students who actually received the meal. Students who did not eat will have their reserved amount released.</p>
            <form id="mealServingLookupForm" class="actions" style="align-items:end">
                <div class="field">
                    <label>Meal date</label>
                    <input type="date" name="meal_date" value="${esc(mealServingDate)}" required>
                </div>
                <div class="field">
                    <label>Meal type</label>
                    <select name="meal_type">
                        ${[['breakfast','Breakfast'],['lunch','Lunch'],['dinner','Dinner']].map(([value,label]) =>
                            `<option value="${value}" ${mealServingType === value ? 'selected' : ''}>${label}</option>`
                        ).join('')}
                    </select>
                </div>
                <button class="btn outline" type="submit">Load students</button>
            </form>
            ${mealServingRoster.length || mealServingConfirmation ? `
                <h3 style="margin-top:16px">${esc(mealServingType.charAt(0).toUpperCase() + mealServingType.slice(1))} · ${esc(mealServingDate)}</h3>
            ` : ''}
            ${servingStatus}
        </section>
    `);
}
function guardManagement() {
    const guards = staffMembers.filter(
        staff => staff.staff_role === 'guard'
    );

    const guardRows = renderLimitedTableRows(
        guards,
        'guard-account-list',
        guard => `
            <tr>
                <td><strong>${esc(guard.full_name)}</strong></td>
                <td>${esc(guard.staff_code)}</td>
                <td>${esc(String(guard.created_at || '').slice(0, 10) || '—')}</td>
                <td><div class="guard-row-actions"><button class="btn small outline" type="button" data-action="reset-guard-password-${Number(guard.staff_record_id)}">Change password</button><button class="btn small danger" type="button" data-action="remove-guard-${Number(guard.staff_record_id)}">Remove</button></div></td>
            </tr>
        `,
        4,
        '<tr><td colspan="4" style="text-align:center">No guard accounts created yet.</td></tr>'
    );

    return shell(
        'Guard Management',
        `
        <div class="grid two guard-management-grid">
            <section class="card">
                <h2>Create Guard Account</h2>

                <p class="subtle">
                    Create a login account for a security guard assigned
                    to ${esc(state.mess)}.
                </p>

                <form id="guardForm">
                    <div class="field">
                        <label>Full name</label>
                        <input
                            type="text"
                            name="full_name"
                            placeholder="Enter guard's full name"
                            required
                        >
                    </div>

                    <div class="field">
                        <label>Guard ID / Login ID</label>
                        <input
                            type="text"
                            name="staff_code"
                            placeholder="Example: G0001"
                            required
                        >
                    </div>

                    <div class="field">
                        <label>Initial password</label>
                        <input
                            type="password"
                            name="password"
                            placeholder="Create a password"
                            minlength="8"
                            required
                        >
                    </div>

                    <button class="btn" type="submit">
                        Create Guard Account
                    </button>
                </form>

                <p class="subtle">
                    Give the Guard ID and initial password to the guard
                    so they can log in to the mobile app.
                </p>
            </section>

            <section class="card">
                <div class="topline">
                    <h2>Created Guard Accounts</h2>
                </div>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Full name</th>
                            <th>Guard ID</th>
                            <th>Created date</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${guardRows}
                    </tbody>
                </table>
            </div>
            </section>
        </div>
        `
    );
}

function managerNoticesSection() {
    const floorOptions = messFloors.map(floor => '<option value="' + Number(floor.id) + '">' + esc(floor.name) + '</option>').join('');
    const blockOptions = messBlocks.map(block => '<option value="' + Number(block.id) + '">' + esc(block.name) + '</option>').join('');
    const studentOptions = state.members.filter(member => member[4] === 'Active').map(member => '<option value="' + Number(member[14]) + '">' + esc(member[0]) + ' · ' + esc(member[1]) + '</option>').join('');
    return '<section class="card manager-notices-section"><h2>Manager notices</h2>' +
        '<p class="subtle">Send a message to all active students, a floor, a block, or one student in ' + esc(state.mess) + '. Saved notices remain in the student Notifications page if push delivery fails.</p>' +
        '<form id="managerNoticeForm">' +
        '<div class="field"><label>Title</label><input name="title" maxlength="120" required placeholder="Notice title"></div>' +
        '<div class="field"><label>Message</label><textarea name="body" maxlength="2000" rows="4" required placeholder="Write your notice..."></textarea></div>' +
        '<div class="field"><label>Send to</label><select name="target_type" required><option value="whole_mess">Whole mess</option><option value="floor">One floor</option><option value="block">One block</option><option value="individual_student">One student</option></select></div>' +
        '<div class="field"><label>Floor (floor target)</label><select name="floor_id"><option value="">Select floor</option>' + floorOptions + '</select></div>' +
        '<div class="field"><label>Block (block target)</label><select name="block_id"><option value="">Select block</option>' + blockOptions + '</select></div>' +
        '<div class="field"><label>Student (individual target)</label><select name="student_id"><option value="">Select student</option>' + studentOptions + '</select></div>' +
        '<button class="btn" type="submit">Send notice</button></form></section>';
}

function mealFinance() {
    const activeMembers = state.members.filter(member => member[4] === 'Active');
    const memberOptions = activeMembers.map(member =>
        `<option value="${Number(member[5])}">${esc(member[0])} · ${esc(member[1])}</option>`
    ).join('');
    const currentMonth = getBangladeshMonthString();
    const currentTopupRequests = mealWalletTopupRequests.filter(request =>
        getBangladeshMonthOf(request.created_at) === currentMonth
    );
    const topupRequestRows = renderLimitedTableRows(
        currentTopupRequests,
        'meal-topup-requests',
        request => {
            const status = String(request.status || 'pending').toLowerCase();
            const actionButtons = status === 'pending'
                ? `<button class="btn small" type="button" data-action="approve-meal-topup-${Number(request.id)}">Approve</button>
                   <button class="btn small secondary" type="button" data-action="reject-meal-topup-${Number(request.id)}">Reject</button>`
                : '<span class="subtle">Reviewed</span>';
            const reference = request.transaction_id ? esc(request.transaction_id) : '—';
            const note = request.review_note || request.student_note
                ? `<div class="subtle">${esc(request.review_note || request.student_note)}</div>`
                : '';
            const submitted = String(request.created_at || '').slice(0, 16);
            return `
                <tr>
                    <td><strong>${esc(request.full_name)}</strong><div class="subtle">${esc(request.login_id || '')}</div></td>
                    <td>${esc(request.room_label || '—')}</td>
                    <td><strong>${money(request.amount)}</strong></td>
                    <td>${esc(String(request.payment_method || '').toUpperCase())}</td>
                    <td>${reference}</td>
                    <td>${esc(submitted)}</td>
                    <td><strong>${esc(status.charAt(0).toUpperCase() + status.slice(1))}</strong>${note}</td>
                    <td><div class="actions">${actionButtons}</div></td>
                </tr>
            `;
        },
        8,
        '<tr><td colspan="8" class="empty">No top-up requests submitted this month.</td></tr>'
    );

    const walletRows = renderLimitedTableRows(
        mealWallets,
        'meal-student-wallets',
        wallet => `
            <tr>
                <td><strong>${esc(wallet.full_name)}</strong><div class="subtle">${esc(wallet.login_id || '')}</div></td>
                <td>${esc(wallet.room_label || '—')}</td>
                <td>${money(wallet.balance)}</td>
                <td>${money(wallet.reserved_balance)}</td>
                <td><strong>${money(wallet.available_balance)}</strong></td>
            </tr>
        `,
        5,
        '<tr><td colspan="5" class="empty">No active students found.</td></tr>'
    );

    const currentFoodExpenses = mealFoodExpenses.filter(expense =>
        getBangladeshMonthOf(expense.purchase_date) === currentMonth
    );
    const currentFoodTotal = currentFoodExpenses.reduce((sum, expense) =>
        sum + Number(expense.amount || 0), 0
    );
    const foodExpenseRows = renderLimitedTableRows(
        currentFoodExpenses,
        'meal-finance-food-purchases',
        expense => `
            <tr>
                <td>${esc(expense.purchase_date || '—')}</td>
                <td>${esc(expense.merchant || '—')}</td>
                <td>${esc(String(expense.items_text || '—').slice(0, 180))}</td>
                <td><strong>${money(expense.amount)}</strong></td>
            </tr>
        `,
        4,
        '<tr><td colspan="4" class="empty">No food purchases recorded this month.</td></tr>',
        8
    );

    return shell('Meal Finance', `
        <div class="grid stats">
            <div class="card">
                <div class="stat-label">Active student wallets</div>
                <div class="stat-value">${mealWallets.length}</div>
            </div>
            <div class="card">
                <div class="stat-label">Breakfast price</div>
                <div class="stat-value">${money(mealPrices.breakfast || 0)}</div>
            </div>
            <div class="card">
                <div class="stat-label">Lunch price</div>
                <div class="stat-value">${money(mealPrices.lunch || 0)}</div>
            </div>
            <div class="card">
                <div class="stat-label">Dinner price</div>
                <div class="stat-value">${money(mealPrices.dinner || 0)}</div>
            </div>
        </div>

        <div class="grid two">
            <section class="card">
                <h2>Meal prices</h2>
                <p class="subtle">Set the price students will pay for each meal. The suggested starting prices are ৳30, ৳50 and ৳40. Future bookings will use the latest saved price; existing bookings will keep their original price once reservation billing is enabled.</p>
                <form id="mealPricesForm">
                    <div class="field">
                        <label>Breakfast price (৳)</label>
                        <input type="number" name="breakfast" min="0" max="1000000" step="0.01" value="${Number(mealPrices.breakfast || 0).toFixed(2)}" required>
                    </div>
                    <div class="field">
                        <label>Lunch price (৳)</label>
                        <input type="number" name="lunch" min="0" max="1000000" step="0.01" value="${Number(mealPrices.lunch || 0).toFixed(2)}" required>
                    </div>
                    <div class="field">
                        <label>Dinner price (৳)</label>
                        <input type="number" name="dinner" min="0" max="1000000" step="0.01" value="${Number(mealPrices.dinner || 0).toFixed(2)}" required>
                    </div>
                    <button class="btn" type="submit">Save meal prices</button>
                </form>
            </section>

            <section class="card">
                <h2>Add money to a student wallet</h2>
                <p class="subtle">Use this for cash received directly or for manual balance corrections. Student-submitted requests appear below and must be verified before their balance changes.</p>
                <form id="mealTopupForm">
                    <div class="field">
                        <label>Student</label>
                        <select name="membership_id" required ${activeMembers.length ? '' : 'disabled'}>
                            <option value="">Select a student</option>${memberOptions}
                        </select>
                    </div>
                    <div class="field">
                        <label>Amount (৳)</label>
                        <input type="number" name="amount" min="0.01" max="1000000" step="0.01" placeholder="Example: 500" required>
                    </div>
                    <div class="field">
                        <label>Note (optional)</label>
                        <input type="text" name="note" maxlength="255" placeholder="Cash received">
                    </div>
                    <button class="btn" type="submit" ${activeMembers.length ? '' : 'disabled'}>Add wallet balance</button>
                </form>
                ${activeMembers.length ? '' : '<p class="subtle">There are no active students to top up yet.</p>'}
            </section>
        </div>

        <section class="card" style="margin-top:14px">
            <h2>Student top-up requests · ${currentMonth}</h2>
            <p class="subtle">Review the student's payment details. Approving a request adds the money to their wallet; rejecting it leaves the balance unchanged.</p>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>Student</th><th>Room</th><th>Amount</th><th>Method</th><th>Transaction ID</th><th>Submitted</th><th>Status</th><th>Action</th></tr>
                    </thead>
                    <tbody>${topupRequestRows}</tbody>
                </table>
            </div>
        </section>

        <section class="card" style="margin-top:14px">
            <h2>Student meal wallets</h2>
            <p class="subtle">Available balance is total wallet funds minus the amount reserved for upcoming meals. Confirmed meals are charged from the wallet.</p>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>Student</th><th>Room</th><th>Wallet balance</th><th>Reserved</th><th>Available balance</th></tr>
                    </thead>
                    <tbody>${walletRows}</tbody>
                </table>
            </div>
        </section>

        <section class="card" style="margin-top:14px">
            <div class="topline">
                <div>
                    <h2>Food & grocery purchases · ${currentMonth}</h2>
                    <p class="subtle">Receipt-scanned food costs are kept separate from student wallet charges and shared bills.</p>
                </div>
                <button class="btn outline" type="button" data-page="AI Receipt Scanner">Scan a receipt</button>
            </div>
            <div class="stat-value">${money(currentFoodTotal)}</div>
            <div class="subtle">${currentFoodExpenses.length} purchase receipts recorded this month</div>
            <div class="table-wrap" style="margin-top:10px">
                <table>
                    <thead><tr><th>Date</th><th>Shop</th><th>Items</th><th>Cost</th></tr></thead>
                    <tbody>${foodExpenseRows || '<tr><td colspan="4" class="empty">No food purchases recorded this month.</td></tr>'}</tbody>
                </table>
            </div>
        </section>
    `);
}

function cleaning() {
    const currentMonth = getBangladeshMonthString();
    const currentMonthDuties = cleaningDuties.filter(duty =>
        getBangladeshMonthOf(duty.duty_date) === currentMonth
    );
    const allActiveMembers = state.members.filter(member => member[4] === 'Active');
    const activeMembers = allActiveMembers.filter(member => {
        if (cleaningScopeType === 'block') {
            return Number(member[10]) === Number(cleaningBlockId) && Number(member[12]) === Number(cleaningFloorId);
        }
        if (cleaningScopeType === 'floor') return Number(member[12]) === Number(cleaningFloorId);
        return true;
    });
    const completedDuties = currentMonthDuties.filter(duty => Boolean(duty.completed_at)).length;
    const pendingDuties = currentMonthDuties.length - completedDuties;
    const dutyRows = renderLimitedTableRows(
        currentMonthDuties, 'cleaning-assignments',
        duty => {
            const date = String(duty.duty_date || '').slice(0, 10);
            const displayDate = date ? new Date(`${date}T00:00:00`).toLocaleDateString('en-GB',{weekday:'short',day:'2-digit',month:'short',year:'numeric'}) : '—';
            const student = allActiveMembers.find(member => Number(member[5]) === Number(duty.membership_id));
            const completed = Boolean(duty.completed_at);
            const completedRaw = String(duty.completed_at || '');
            const completedDate = completed
                ? new Date(completedRaw.includes('T') ? completedRaw : `${completedRaw.replace(' ', 'T')}Z`)
                : null;
            const completedLabel = completedDate && !Number.isNaN(completedDate.getTime())
                ? completedDate.toLocaleString('en-GB',{day:'2-digit',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit'})
                : '';
            return `<tr>
                <td>${esc(displayDate)}</td><td><strong>${esc(duty.duty_name)}</strong></td>
                <td>${esc(duty.scope_label || 'Whole mess')}</td><td>${esc(duty.full_name || student?.[0] || 'Unknown')}</td>
                <td>${esc(student?.[1] || '—')}</td>
                <td>${completed ? pill('Completed','green') : pill('Not completed','amber')}${completedLabel ? `<div class="subtle" style="font-size:11px;margin-top:4px">${esc(completedLabel)}</div>` : ''}</td>
            </tr>`;
        },
        6, '<tr><td colspan="6" style="text-align:center;padding:20px">No cleaning duties assigned yet.</td></tr>'
    );
    const memberOptions = activeMembers.map(member => `<option value="${Number(member[5])}">${esc(member[0])} · ${esc(member[1])}</option>`).join('');

    return shell('Cleaning schedule', `
        <div class="grid two">
            <section class="card">
                <h2>Assign a cleaning duty</h2>
                <p class="subtle">Choose the area for the task, then assign a student who belongs to that area. The student will receive an in-app notification.</p>
                <form id="dutyForm">
                    <div class="field"><label>Duty date</label><input type="date" name="duty_date" value="${getBangladeshDateString()}" min="${getBangladeshDateString()}" required></div>
                    <div class="field"><label>Cleaning task</label><input type="text" name="duty_name" maxlength="100" placeholder="Example: Staircase cleaning" required></div>
                    ${areaScopeFields('duty', cleaningScopeType, cleaningBlockId, cleaningFloorId)}
                    <div class="field"><label>Assign to student</label>
                        <select id="dutyMembershipId" name="membership_id" required ${activeMembers.length ? '' : 'disabled'}>
                            <option value="">Select a student</option>${memberOptions}
                        </select>
                    </div>
                    <button class="btn" type="submit" ${activeMembers.length ? '' : 'disabled'}>Assign duty</button>
                </form>
                ${activeMembers.length ? '' : '<p id="dutyNoMembers" class="subtle">No active students are assigned to the selected area. Assign students from the Members page first.</p>'}
            </section>
            <section class="card">
                <h2>Cleaning schedule summary</h2>
                <div class="stat-value">${cleaningDuties.length}</div><p class="subtle">Total cleaning assignments in your mess.</p>
                <div class="rowline"><span>Active students</span><strong>${allActiveMembers.length}</strong></div>
                <div class="rowline"><span>Assigned duties</span><strong>${cleaningDuties.length}</strong></div>
                <div class="rowline"><span>Completed duties</span><strong>${completedDuties}</strong></div>
                <div class="rowline"><span>Not completed</span><strong>${pendingDuties}</strong></div>
            </section>
        </div>
        <section class="card" style="margin-top:14px">
            <h2>All Cleaning Assignments</h2>
            <div class="table-wrap"><table>
                <thead><tr><th>Date</th><th>Cleaning task</th><th>Area</th><th>Assigned student</th><th>Student ID</th><th>Completion</th></tr></thead>
                <tbody>${dutyRows}</tbody>
            </table></div>
        </section>
    `);
}
function entryExit() {
    const records = gateRecords || [];
    const audits = gateAuditLogs || [];
    const currentMonth = getBangladeshMonthString();
    const currentMonthRecords = records.filter(record =>
        getBangladeshMonthOf(record.occurred_at) === currentMonth
    );

    const today = getBangladeshDateString();
    const todayRecords = currentMonthRecords.filter(
        record => getBangladeshDateOf(record.occurred_at) === today
    );

    const todayEntries = todayRecords.filter(
        record => record.event_type === 'ENTRY'
    ).length;

    const todayExits = todayRecords.filter(
        record => record.event_type === 'EXIT'
    ).length;

    function formatGateTime(value) {
        // API DATETIME values without an offset are UTC. Use the shared parser
        // and render explicitly in Bangladesh time instead of browser-local time.
        const parsed = parseApiTimestamp(value);

        if (Number.isNaN(parsed.getTime())) {
            return value || '—';
        }

        return parsed.toLocaleString('en-GB', {
            timeZone: 'Asia/Dhaka',
            day: '2-digit',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit'
        });
    }

    function parseAuditValue(value) {
        if (!value) return {};

        if (typeof value === 'object') return value;

        try {
            return JSON.parse(value);
        } catch {
            return {};
        }
    }

    const recordRows = renderLimitedTableRows(
        currentMonthRecords,
        'gate-entry-exit-records',
        record => `
            <tr>
                <td>${esc(formatGateTime(record.occurred_at))}</td>
                <td><strong>${esc(record.student_name || 'Unknown')}</strong></td>
                <td>${pill(record.event_type, record.event_type === 'ENTRY' ? 'green' : 'amber')}</td>
                <td>${esc(record.guard_name || 'Unknown guard')}</td>
                <td>${record.corrected_at ? pill('Corrected', 'amber') : pill('Original', 'green')}</td>
            </tr>
        `,
        5,
        '<tr><td colspan="5" style="text-align:center;padding:20px">No entry or exit records have been submitted yet.</td></tr>'
    );

    const auditRows = renderLimitedTableRows(
        audits,
        'gate-correction-audit',
        log => {
            const oldValue = parseAuditValue(log.old_value);
            const newValue = parseAuditValue(log.new_value);
            return `
                <tr>
                    <td>${esc(formatGateTime(log.created_at))}</td>
                    <td>${esc(log.student_name || 'Unknown')}</td>
                    <td>${esc(oldValue.event_type || '—')} → ${esc(newValue.event_type || '—')}</td>
                    <td>${esc(log.actor_name || 'Unknown manager')}</td>
                    <td>${esc(log.reason || 'No reason recorded')}</td>
                </tr>
            `;
        },
        5,
        '<tr><td colspan="5" style="text-align:center;padding:20px">No corrections have been made yet.</td></tr>'
    );

    const correctionForm = currentMonthRecords.length
        ? `
            <form id="correctionForm">

                <div class="field">
                    <label>Select gate record</label>

                    <select name="record_id" required>
                        ${currentMonthRecords.map(record => `
                            <option value="${Number(record.id)}">
                                ${esc(record.student_name)}
                                · ${esc(record.event_type)}
                                · ${esc(formatGateTime(record.occurred_at))}
                            </option>
                        `).join('')}
                    </select>
                </div>

                <div class="field">
                    <label>Correct event type</label>

                    <select name="event_type" required>
                        <option value="ENTRY">ENTRY</option>
                        <option value="EXIT">EXIT</option>
                    </select>
                </div>

                <div class="field">
                    <label>Reason for correction</label>

                    <textarea
                        name="reason"
                        required
                        minlength="5"
                        placeholder="Explain why this record needs correction..."
                    ></textarea>
                </div>

                <button class="btn" type="submit">
                    Save correction
                </button>

            </form>
        `
        : `
            <div class="empty">
                No gate records available for correction.
            </div>
        `;

    return shell(
        'Entry / exit management',
        `
        <div class="grid three">

            <div class="card">
                <div class="stat-label">Entries today</div>
                <div class="stat-value">${todayEntries}</div>
            </div>

            <div class="card">
                <div class="stat-label">Exits today</div>
                <div class="stat-value">${todayExits}</div>
            </div>

            <div class="card">
                <div class="stat-label">Total records loaded</div>
                <div class="stat-value">${currentMonthRecords.length}</div>
            </div>

        </div>

        <section class="card" style="margin-top:14px">

            <div class="topline">
                <h2>Live Gate Records · ${currentMonth}</h2>


            </div>

            <p class="subtle">
                Entry and exit events recorded by security guards.
                Timestamps are generated by the server.
            </p>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Date & time</th>
                            <th>Student</th>
                            <th>Event</th>
                            <th>Guard</th>
                            <th>Status</th>
                        </tr>
                    </thead>

                    <tbody>
                        ${recordRows}
                    </tbody>
                </table>
            </div>

        </section>

        <section class="card" style="margin-top:14px">

            <h2>Correct a Gate Record</h2>

            <p class="subtle">
                Only managers can correct an event. Every correction
                requires a reason and is saved in the audit history.
            </p>

            ${correctionForm}

        </section>

        <section class="card" style="margin-top:14px">

            <h2>Correction Audit History</h2>

            <p class="subtle">
                Original event type, corrected type, manager,
                correction time and reason.
            </p>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Correction time</th>
                            <th>Student</th>
                            <th>Change</th>
                            <th>Manager</th>
                            <th>Reason</th>
                        </tr>
                    </thead>

                    <tbody>
                        ${auditRows}
                    </tbody>
                </table>
            </div>

        </section>
        `
    );
}
function gateAuditPreview(){return shell('Entry / exit records',`<div class="notice" style="margin-bottom:14px">Phase 2 preview · Guard-recorded movement. The guard sets the event time; the manager can correct mistakes with an audit trail.</div><div class="grid two"><section class="card"><h2>Movement records</h2><table><thead><tr><th>Time</th><th>Student</th><th>Type</th><th>Recorded by</th><th>Edits</th></tr></thead><tbody>${state.movement.map((m,i)=>`<tr><td>${m[0]}</td><td>${m[1]}</td><td>${m[2]}</td><td>${m[3]}</td><td>${m[4]}</td></tr>`).join('')}</tbody></table></section><section class="card"><h2>Correct a record</h2><form id="correctionForm"><div class="field"><label>Record</label><select name="record">${state.movement.map((m,i)=>`<option value="${i}">${m[0]} · ${m[1]} · ${m[2]}</option>`).join('')}</select></div><div class="field"><label>New type</label><select name="type"><option>Entry</option><option>Exit</option></select></div><div class="field"><label>Reason (required)</label><textarea name="reason" required placeholder="Why is this correction needed?"></textarea></div><button class="btn">Save correction</button></form><p class="subtle">The original record, your name, the time and your reason stay in the audit log.</p></section></div>`)}
function issues() {
    const allIssues = Array.isArray(state.issues) ? state.issues : [];
    const currentMonth = getBangladeshMonthString();
    const currentMonthIssues = allIssues.filter(issue =>
        getBangladeshMonthOf(issue[3]) === currentMonth
    );

    const filter = state.issueFilter || 'All';

    const visibleIssues = filter === 'Open'
        ? currentMonthIssues.filter(
            issue => String(issue[4]).toLowerCase() === 'open'
        )
        : currentMonthIssues;

    let selected = visibleIssues.find(
        issue => Number(issue[5]) === Number(state.selectedIssueId)
    ) || visibleIssues[0] || null;

    if (selected) {
        state.selectedIssueId = Number(selected[5]);
    } else {
        state.selectedIssueId = null;
    }

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, character => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;'
        })[character]);
    }

    function formatIssueDate(value) {
        if (!value) return '—';

        const date = new Date(String(value).replace(' ', 'T'));

        if (Number.isNaN(date.getTime())) {
            return escapeHtml(value);
        }

        return date.toLocaleString('en-GB', {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit'
        });
    }

    const openCount = currentMonthIssues.filter(
        issue => String(issue[4]).toLowerCase() === 'open'
    ).length;

    const rows = renderLimitedTableRows(
        visibleIssues,
        'issue-reports',
        issue => {
            const status = String(issue[4] || 'Open');
            return `
                <tr>
                    <td>${escapeHtml(issue[0])}</td>
                    <td>${escapeHtml(issue[1])}</td>
                    <td>${escapeHtml(issue[2])}</td>
                    <td>${formatIssueDate(issue[3])}</td>
                    <td>${pill(
                        escapeHtml(status),
                        status.toLowerCase() === 'open' ? 'amber' : 'green'
                    )}</td>
                    <td>
                        ${button(
                            Number(issue[5]) === Number(state.selectedIssueId) ? 'Selected' : 'View',
                            `select-issue-${Number(issue[5])}`,
                            'small outline'
                        )}
                    </td>
                </tr>
            `;
        },
        6,
        '<tr><td colspan="6">No student reports found.</td></tr>'
    );

    const detailPanel = selected
        ? `
            <h2>Report from ${escapeHtml(selected[0])}</h2>

            <p class="subtle">
                ${escapeHtml(selected[1])} ·
                ${formatIssueDate(selected[3])}
            </p>

            <div class="notice" style="margin-bottom:14px">
                ${escapeHtml(selected[2])}
            </div>

            ${
                selected[6]
                    ? `
                        <h3>Previous manager reply</h3>
                        <div class="notice" style="margin-bottom:14px">
                            ${escapeHtml(selected[6])}
                        </div>
                    `
                    : ''
            }

            <form id="replyForm">
                <input
                    type="hidden"
                    name="issue_id"
                    value="${Number(selected[5])}"
                >

                <div class="field">
                    <label>Your reply</label>
                    <textarea
                        name="reply"
                        required
                        placeholder="Write your response to this student..."
                    ></textarea>
                </div>

                <button class="btn" style="width:100%">
                    Send reply
                </button>
            </form>

            <p class="subtle">
                The student will receive a notification when you reply.
            </p>
        `
        : `
            <h2>No report selected</h2>
            <p class="subtle">
                Student reports will appear here. Select a report to view it.
            </p>
        `;

    return shell(
        'Issues & comments',
        `
        <div class="card">

            <div class="actions" style="margin-bottom:14px">

                ${button(
                    `Open · ${openCount}`,
                    'issue-open',
                    filter === 'Open' ? '' : 'outline'
                )}

                ${button(
                    `All · ${currentMonthIssues.length}`,
                    'issue-all',
                    filter === 'All' ? '' : 'outline'
                )}

            </div>

            <div class="grid two">

                <section class="table-wrap">

                    <table>
                        <thead>
                            <tr>
                                <th>Student</th>
                                <th>Topic</th>
                                <th>Message</th>
                                <th>Received</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>
                            ${rows}
                        </tbody>
                    </table>

                </section>

                <section class="card" style="background:#f9fbfa">

                    ${detailPanel}

                </section>

            </div>

        </div>

        ${managerNoticesSection()}

        ${mealFeedbackSection()}
        `
    );
}

function formatMealRatingDate(dateValue, includeWeekday = false) {
    const match = String(dateValue || '').slice(0, 10).match(/^(\d{4})-(\d{2})-(\d{2})$/);
    if (!match) return 'Unknown date';

    const date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3])));
    const options = {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC'
    };
    if (includeWeekday) options.weekday = 'long';

    return new Intl.DateTimeFormat('en-GB', options).format(date);
}

function mealRatingCards(date, dateRatings) {
    const mealTypes = [
        ['breakfast', 'Breakfast'],
        ['lunch', 'Lunch'],
        ['dinner', 'Dinner']
    ];

    return `
        <div class="meal-rating-cards">
            ${mealTypes.map(([mealType, label]) => {
                const items = dateRatings.filter(item =>
                    String(item.meal_type || '').toLowerCase() === mealType
                );
                const scores = items
                    .map(item => Number(item.rating))
                    .filter(score => Number.isFinite(score) && score >= 1 && score <= 5);
                const average = scores.length
                    ? (scores.reduce((sum, score) => sum + score, 0) / scores.length).toFixed(1)
                    : '—';
                const comments = items.filter(item => String(item.comment || '').trim());
                const commentKey = date + ':' + mealType;
                const commentsExpanded = expandedMealRatingComments.has(commentKey);
                const commentsHtml = commentsExpanded
                    ? (comments.length
                        ? '<div class="meal-rating-comments">' +
                            comments.map(item =>
                                '<article class="meal-rating-comment">' +
                                    '<div class="meal-rating-comment-meta">' +
                                        '<strong>' + esc(item.student_name || 'Student') + '</strong>' +
                                        '<span>' + (Number(item.rating) || 0) + '/5</span>' +
                                    '</div>' +
                                    '<p>' + esc(String(item.comment || '').trim()) + '</p>' +
                                '</article>'
                            ).join('') +
                          '</div>'
                        : '<p class="subtle meal-rating-no-comments">No written comments were submitted for this meal.</p>')
                    : '';

                const roundedAverage = scores.length
                    ? Math.max(0, Math.min(5, Math.round(Number(average))))
                    : 0;

                return `
                    <section class="meal-rating-card">
                        <div class="meal-rating-card-heading">
                            <h3>${label}</h3>
                            <span class="pill">${items.length} ${items.length === 1 ? 'rating' : 'ratings'}</span>
                        </div>
                        <div class="meal-rating-average">${average}${scores.length ? '<small> / 5</small>' : ''}</div>
                        <p class="meal-rating-caption">${scores.length ? 'Average student rating' : 'No ratings submitted'}</p>
                        ${scores.length ? '<div class="meal-rating-stars" aria-label="Average ' + average + ' out of 5">' + '★'.repeat(roundedAverage) + '<span>' + '☆'.repeat(5 - roundedAverage) + '</span></div>' : ''}
                        <div class="meal-rating-comments-action">
                            ${comments.length
                                ? '<button type="button" class="btn outline small" data-action="toggle-meal-rating-comments-' + date + '-' + mealType + '" aria-expanded="' + (commentsExpanded ? 'true' : 'false') + '">' + (commentsExpanded ? 'Hide comments' : 'Show comments (' + comments.length + ')') + '</button>'
                                : '<span class="subtle">No written comments</span>'}
                        </div>
                        ${commentsHtml}
                    </section>
                `;
            }).join('')}
        </div>
    `;
}

function mealFeedbackSection() {
    const today = getBangladeshDateString();
    const firstDate = new Date(today + 'T00:00:00Z');
    firstDate.setUTCDate(firstDate.getUTCDate() - 29);
    const earliestDate = firstDate.toISOString().slice(0, 10);

    const groupedRatings = new Map();
    (Array.isArray(mealRatings) ? mealRatings : []).forEach(item => {
        const date = String(item.meal_date || '').slice(0, 10);
        const mealType = String(item.meal_type || '').toLowerCase();
        if (
            !/^\d{4}-\d{2}-\d{2}$/.test(date) ||
            date < earliestDate ||
            date > today ||
            !['breakfast', 'lunch', 'dinner'].includes(mealType)
        ) {
            return;
        }

        if (!groupedRatings.has(date)) groupedRatings.set(date, []);
        groupedRatings.get(date).push(item);
    });

    const todayRatings = groupedRatings.get(today) || [];
    const previousDates = [...groupedRatings.keys()]
        .filter(date => date < today)
        .sort((a, b) => b.localeCompare(a));
    const totalRatings = [...groupedRatings.values()]
        .reduce((sum, items) => sum + items.length, 0);

    const previousDateSections = previousDates.length
        ? previousDates.map(date => {
            const items = groupedRatings.get(date) || [];
            const expanded = expandedMealRatingDates.has(date);
            return `
                <section class="meal-rating-date-entry">
                    <button
                        type="button"
                        class="meal-rating-date-toggle"
                        data-action="toggle-meal-rating-date-${date}"
                        aria-expanded="${expanded ? 'true' : 'false'}"
                    >
                        <span class="meal-rating-date-label">
                            <strong>${formatMealRatingDate(date, true)}</strong>
                            <small>${items.length} ${items.length === 1 ? 'rating' : 'ratings'}</small>
                        </span>
                        <span class="meal-rating-date-action">${expanded ? 'Hide ratings ▲' : 'View ratings ▼'}</span>
                    </button>
                    ${expanded ? '<div class="meal-rating-date-content">' + mealRatingCards(date, items) + '</div>' : ''}
                </section>
            `;
        }).join('')
        : '<p class="subtle">No previous meal ratings in the last 30 days.</p>';

    return `
        <section class="card meal-feedback-section" style="margin-top:14px">
            <div class="meal-feedback-heading">
                <div>
                    <h2>Student Meal Feedback & Reviews</h2>
                    <p class="subtle">Average ratings for each meal, with student comments available when expanded.</p>
                </div>
                <span class="pill">${totalRatings} ratings · Last 30 days</span>
            </div>

            <section class="meal-rating-today">
                <div class="meal-rating-section-title">
                    <h3>Today's ratings</h3>
                    <span class="subtle">${formatMealRatingDate(today, true)}</span>
                </div>
                ${mealRatingCards(today, todayRatings)}
            </section>

            <section class="meal-rating-history">
                <div class="meal-rating-section-title">
                    <h3>Previous dates</h3>
                    <span class="subtle">${previousDates.length} ${previousDates.length === 1 ? 'date' : 'dates'}</span>
                </div>
                <div class="meal-rating-date-list">
                    ${previousDateSections}
                </div>
            </section>
        </section>
    `;
}


function csvCell(value) {
    let text = value === null || value === undefined ? '' : String(value);
    if (/^[\\t\\r ]*[=+@-]/.test(text)) text = "'" + text;
    return '"' + text.replace(/"/g, '""') + '"';
}

function downloadCsvFile(filename, headers, rows) {
    const csv = '\uFEFF' + [headers, ...rows]
        .map(row => row.map(csvCell).join(','))
        .join('\r\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    link.style.display = 'none';
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function reportMonthKey(value) {
    return getBangladeshMonthOf(value);
}

function downloadMonthlyReport(reportType, month) {
    const rows = [];
    let headers = [];
    let fileLabel = '';

    if (reportType === 'rent') {
        fileLabel = 'rent';
        headers = [
            'Report month', 'Student', 'Login ID', 'Current membership status',
            'Current rent setting (reference)', 'Approved payments',
            'Pending payments', 'Rejected payments',
            'Balance vs current rent setting', 'Payment status', 'Payment details'
        ];

        const payments = (state.payments || []).filter(payment => payment[1] === month);
        const monthStart = month + '-01';
        const [yearNumber, monthNumber] = month.split('-').map(Number);
        const nextMonthDate = new Date(yearNumber, monthNumber, 1);
        const nextMonthStart = [
            nextMonthDate.getFullYear(),
            String(nextMonthDate.getMonth() + 1).padStart(2, '0'),
            '01'
        ].join('-');
        const membersInMonth = (state.members || []).filter(member => {
            const joinedDate = String(member[8] || '').slice(0, 10);
            const leftDate = String(member[9] || '').slice(0, 10);
            return (!joinedDate || joinedDate < nextMonthStart) &&
                (!leftDate || leftDate >= monthStart);
        });

        membersInMonth.forEach(member => {
            const memberPayments = payments.filter(payment => {
                if (payment[8] && member[1]) {
                    return String(payment[8]).toLowerCase() === String(member[1]).toLowerCase();
                }
                return String(payment[0] || '').trim().toLowerCase() ===
                    String(member[0] || '').trim().toLowerCase();
            });

            const totalFor = statuses => memberPayments
                .filter(payment => statuses.includes(String(payment[5] || '').toLowerCase()))
                .reduce((sum, payment) => sum + Number(payment[2] || 0), 0);

            const approved = totalFor(['approved']);
            const pending = totalFor(['submitted', 'pending']);
            const rejected = totalFor(['rejected']);
            const rent = Number(member[3] || 0);
            let status = 'No payment submitted';

            if (rent <= 0 && !memberPayments.length) status = 'No rent set';
            else if (rent > 0 && approved >= rent) status = 'Paid';
            else if (pending > 0 && approved > 0) status = 'Partially paid; pending review';
            else if (pending > 0) status = 'Pending review';
            else if (approved > 0) status = 'Partially paid';
            else if (rejected > 0) status = 'Rejected';

            const details = memberPayments.map(payment =>
                [payment[2], payment[5], payment[3], payment[4], payment[7]]
                    .filter(value => value !== null && value !== undefined && value !== '')
                    .join(' / ')
            ).join(' | ');

            rows.push([
                month, member[0], member[1], member[4], rent, approved, pending,
                rejected, rent > 0 ? Math.max(0, rent - approved) : '',
                status, details
            ]);
        });
    }

    if (reportType === 'expense') {
        fileLabel = 'expense';
        headers = [
            'Record type', 'Report month', 'Student', 'Login ID',
            'Current membership status', 'Expense category', 'Sharing area', 'Amount',
            'Allocated total', 'Member count', 'Payment method',
            'Transaction reference', 'Status', 'Recorded at'
        ];

        (state.expenses || [])
            .filter(expense => reportMonthKey(expense[2]) === month)
            .forEach(expense => rows.push([
                'Shared expense', month, '', '', '', expense[0] || '',
                expense[7] || 'Whole mess', Number(expense[1] || 0),
                Number(expense[3] || 0), Number(expense[4] || 0), '', '', '',
                expense[6] || ''
            ]));

        (expenseShares || [])
            .filter(share => reportMonthKey(share.bill_month) === month)
            .forEach(share => rows.push([
                'Member share', month, share.full_name || '', share.login_id || '',
                share.membership_status || '', share.expense_type || '',
                share.scope_label || 'Whole mess', Number(share.share_amount || 0),
                '', '', '', '', '', ''
            ]));

        (state.expensePayments || [])
            .filter(payment => reportMonthKey(payment[2]) === month)
            .forEach(payment => rows.push([
                'Member bill payment', month, payment[0] || '', payment[1] || '',
                '', '', '', Number(payment[3] || 0), '', '', payment[4] || '',
                payment[5] || '', payment[6] || '', payment[8] || ''
            ]));
    }

    if (reportType === 'meal') {
        fileLabel = 'meal';
        headers = [
            'Record type', 'Date', 'Student', 'Membership ID', 'Meal type',
            'Breakfast selected', 'Lunch selected', 'Dinner selected',
            'Planned count', 'Actual served count'
        ];
        (mealPlans || [])
            .filter(plan => reportMonthKey(plan.plan_date) === month)
            .forEach(plan => rows.push([
                'Student meal plan', String(plan.plan_date || '').slice(0, 10),
                plan.full_name || '', plan.membership_id || '', '',
                Number(plan.breakfast) === 1 || plan.breakfast === true ? 'Yes' : 'No',
                Number(plan.lunch) === 1 || plan.lunch === true ? 'Yes' : 'No',
                Number(plan.dinner) === 1 || plan.dinner === true ? 'Yes' : 'No',
                '', ''
            ]));
        (actualMealRecords || [])
            .filter(record => reportMonthKey(record.meal_date) === month)
            .forEach(record => rows.push([
                'Actual meals served', String(record.meal_date || '').slice(0, 10),
                '', '', record.meal_type || '', '', '', '',
                record.planned_count ?? '', record.actual_count ?? ''
            ]));
        rows.sort((a, b) => String(a[1]).localeCompare(String(b[1])));
    }

    if (reportType === 'movement') {
        fileLabel = 'entry-exit';
        headers = [
            'Record type', 'Timestamp', 'Student', 'Event type', 'Guard / Manager',
            'Corrected', 'Previous event type', 'New event type', 'Correction reason'
        ];

        (gateRecords || [])
            .filter(record => reportMonthKey(record.occurred_at) === month)
            .forEach(record => rows.push([
                'Gate event', record.occurred_at || '', record.student_name || '',
                record.event_type || '', record.guard_name || '',
                record.corrected_at ? 'Yes' : 'No', '', '', ''
            ]));

        const parseAudit = value => {
            if (!value) return {};
            if (typeof value === 'object') return value;
            try { return JSON.parse(value); } catch { return {}; }
        };

        (gateAuditLogs || [])
            .filter(log => reportMonthKey(log.created_at) === month)
            .forEach(log => {
                const oldValue = parseAudit(log.old_value);
                const newValue = parseAudit(log.new_value);
                rows.push([
                    'Correction audit', log.created_at || '', log.student_name || '',
                    newValue.event_type || '', log.actor_name || '', 'Yes',
                    oldValue.event_type || '', newValue.event_type || '', log.reason || ''
                ]);
            });

        rows.sort((a, b) => String(a[1]).localeCompare(String(b[1])));
    }

    if (!rows.length) {
        notice('No ' + fileLabel + ' report records were found for ' + month + '.');
        return;
    }

    downloadCsvFile(
        'smartmess-' + fileLabel + '-report-' + month + '.csv',
        headers,
        rows
    );
    notice(fileLabel.charAt(0).toUpperCase() + fileLabel.slice(1) +
        ' report for ' + month + ' downloaded.');
}

async function downloadMealFinanceReport(month) {
    const result = await window.smartMessApi.request(
        '/meal-finance-report?month=' + encodeURIComponent(month)
    );
    const rows = [];
    (result.transactions || []).forEach(transaction => {
        const type = String(transaction.transaction_type || '')
            .replace(/_/g, ' ')
            .replace(/\b[a-z]/g, letter => letter.toUpperCase());
        rows.push([
            'Wallet transaction', transaction.transaction_id ?? '',
            transaction.created_at || '', transaction.full_name || '',
            transaction.login_id || '', transaction.room_label || '', type,
            Number(transaction.amount || 0), Number(transaction.balance_after || 0),
            Number(transaction.reserved_balance_after || 0), '', '', '',
            transaction.note || ''
        ]);
    });
    (result.food_expenses || []).forEach(expense => {
        rows.push([
            'Food purchase', expense.id ?? '', expense.purchase_date || '',
            '', '', '', '', Number(expense.amount || 0), '', '',
            expense.merchant || '', expense.items_text || '',
            expense.receipt_filename || '', ''
        ]);
    });
    rows.sort((a, b) => String(a[2]).localeCompare(String(b[2])));
    if (!rows.length) {
        notice('No Meal Finance records were found for ' + month + '.');
        return;
    }
    downloadCsvFile(
        'smartmess-meal-finance-report-' + month + '.csv',
        [
            'Record type', 'Record ID', 'Date', 'Student', 'Login ID', 'Room',
            'Transaction type', 'Amount (BDT)', 'Wallet balance after (BDT)',
            'Reserved balance after (BDT)', 'Shop', 'Items', 'Receipt filename', 'Note'
        ],
        rows
    );
    notice('Meal Finance report for ' + month + ' downloaded.');
}

async function downloadMessFinanceReport(month) {
    const result = await window.smartMessApi.request(
        '/mess-finance?month=' + encodeURIComponent(month)
    );
    const summary = (result.history || []).find(item => item.month === month);
    if (!summary) {
        notice('No Mess Finance summary was found for ' + month + '.');
        return;
    }
    downloadCsvFile(
        'smartmess-mess-finance-report-' + month + '.csv',
        [
            'Report month', 'Rent collected (approved) (BDT)',
            'Shared bills recorded (BDT)', 'Shared bills collected (approved) (BDT)',
            'Meal charges collected (BDT)', 'Confirmed meals charged',
            'Food purchase costs (BDT)', 'Food purchase receipts'
        ],
        [[
            month,
            Number(summary.rent_collected || 0),
            Number(summary.shared_bills_total || 0),
            Number(summary.shared_bills_collected || 0),
            Number(summary.meal_charges_collected || 0),
            Number(summary.served_meals || 0),
            Number(summary.meal_food_costs || 0),
            Number(summary.meal_food_receipts || 0)
        ]]
    );
    notice('Mess Finance report for ' + month + ' downloaded.');
}

function managerReportsSection() {
    const reportTypes = [
        ['Rent report', 'Student rent settings, payment history and approval status.', 'Rent report'],
        ['Expense report', 'Shared bills, member shares and bill payments.', 'Expense report'],
        ['Meal report', 'Student meal selections and actual meals served.', 'Meal report'],
        ['Entry / exit report', 'Gate events and manager correction history.', 'Entry / exit report'],
        ['Meal Finance report', 'Student wallet transactions and receipt-based food purchases.', 'Meal Finance'],
        ['Mess Finance report', 'Monthly totals for rent, shared bills, meal charges and food costs.', 'Mess Finance']
    ];

    const months = previousSixMonthKeys();
    const financeByMonth = new Map(
        (Array.isArray(messFinanceData.history) ? messFinanceData.history : [])
            .map(item => [String(item.month), item])
    );
    const financeSeries = key => months.map(month =>
        Number(financeByMonth.get(month)?.[key] || 0)
    );

    const plannedMeals = buildMonthlySeries(
        mealPlans,
        plan => plan.plan_date,
        plan => Number(Number(plan.breakfast) === 1 || plan.breakfast === true) +
            Number(Number(plan.lunch) === 1 || plan.lunch === true) +
            Number(Number(plan.dinner) === 1 || plan.dinner === true),
        months
    );
    const servedMeals = buildMonthlySeries(
        actualMealRecords,
        record => record.meal_date,
        record => Number(record.actual_count || 0),
        months
    );
    const gateEntries = buildMonthlySeries(
        gateRecords.filter(record => String(record.event_type).toUpperCase() === 'ENTRY'),
        record => record.occurred_at,
        () => 1,
        months
    );
    const gateExits = buildMonthlySeries(
        gateRecords.filter(record => String(record.event_type).toUpperCase() === 'EXIT'),
        record => record.occurred_at,
        () => 1,
        months
    );

    const charts = [
        monthlyReportChart(
            'Rent report',
            'Approved rent payments collected each month.',
            months,
            [{ label: 'Rent collected', values: financeSeries('rent_collected') }],
            'money'
        ),
        monthlyReportChart(
            'Expense report',
            'Shared bills recorded for the mess each month.',
            months,
            [{ label: 'Shared bills', values: financeSeries('shared_bills_total') }],
            'money'
        ),
        monthlyReportChart(
            'Meal report',
            'Meal selections compared with meals confirmed as served.',
            months,
            [
                { label: 'Meals planned', values: plannedMeals },
                { label: 'Meals served', values: servedMeals }
            ]
        ),
        monthlyReportChart(
            'Entry / exit report',
            'Gate entries and exits recorded by guards.',
            months,
            [
                { label: 'Entries', values: gateEntries },
                { label: 'Exits', values: gateExits }
            ]
        ),
        monthlyReportChart(
            'Meal Finance report',
            'Confirmed wallet meal charges compared with receipt-based food costs.',
            months,
            [
                { label: 'Meal charges', values: financeSeries('meal_charges_collected') },
                { label: 'Food costs', values: financeSeries('meal_food_costs') }
            ],
            'money'
        ),
        monthlyReportChart(
            'Mess Finance report',
            'Monthly rent, shared bills, meal charges and food purchase costs.',
            months,
            [
                { label: 'Rent collected', values: financeSeries('rent_collected') },
                { label: 'Shared bills', values: financeSeries('shared_bills_total') },
                { label: 'Meal charges', values: financeSeries('meal_charges_collected') },
                { label: 'Food costs', values: financeSeries('meal_food_costs') }
            ],
            'money'
        )
    ];

    return `
        <section class="card" style="margin-bottom:14px">
            <h2 style="margin-top:0">Manager reports</h2>
            <p class="subtle">Monthly financial, meal and gate activity summaries for the selected mess.</p>
            <div class="actions" style="align-items:end;gap:14px">
                <div class="field" style="margin:0;min-width:190px">
                    <label for="reportMonth">Report month</label>
                    <input
                        id="reportMonth"
                        type="month"
                        value="${esc(reportMonth)}"
                        max="${getBangladeshMonthString()}"
                    >
                </div>
                <p class="subtle" style="margin:0">
                    Select a month, then download the CSV report you need. The graphs show the last six calendar months, including the current month.
                </p>
            </div>
        </section>

        <div class="grid two report-download-grid">
            ${reportTypes.map(([title, description, action]) => `
                <section class="card">
                    <h3>${title}</h3>
                    <p class="subtle">${description}</p>
                    ${button('Download CSV', `export-${action}`, 'outline')}
                </section>
            `).join('')}
        </div>

        <div class="grid two report-chart-grid">
            ${charts.join('')}
        </div>
    `;
}

function reports() {
    return shell('Reports', managerReportsSection());
}

function render(){syncManagerPageUrl();if(state.page==='login'){app.innerHTML=login();return}if(state.page==='signup'){app.innerHTML=signup();return}if(state.page==='forgot'){app.innerHTML=forgotPasswordPage();return}if(state.page==='reset-password'){app.innerHTML=resetPasswordPage();return}if(state.page==='verify-registration'){app.innerHTML=registrationVerificationPage();return}if(state.page==='account'){app.innerHTML=accountSettingsPage();return}const map={'Gate audit preview':gateAuditPreview,'Dashboard':dashboard,'Manage mess':manageMess,'Members':members,'Guard Management':guardManagement,'Rent & payments':rents,'Shared bills':bills,'Meals & menu':meals,'Meal Finance':mealFinance,'AI Receipt Scanner':receiptScanner,'Cleaning':cleaning,'Entry / exit':entryExit,'Issues & comments':issues,'Reports':reports};app.innerHTML=(map[state.page]||dashboard)();const label=document.getElementById('todayLabel');if(label)label.textContent=new Date().toLocaleDateString('en-GB',{day:'2-digit',month:'short',year:'numeric'});}
function notice(msg) {
    const message = String(msg ?? '').trim();
    if (!message) return;

    const previous = app.querySelector('.inline-feedback');
    if (previous) previous.remove();

    const isError = /could not|failed|failure|error|invalid|not found|must\b|please\b|cannot|not loaded|unavailable|already been reviewed/i.test(message);
    const feedback = document.createElement('div');
    feedback.className = `inline-feedback ${isError ? 'error' : 'success'}`;
    feedback.setAttribute('role', isError ? 'alert' : 'status');
    feedback.setAttribute('aria-live', isError ? 'assertive' : 'polite');
    feedback.textContent = message;

    const main = app.querySelector('.main');
    if (main) {
        const header = main.querySelector(':scope > .topline');
        if (header) header.insertAdjacentElement('afterend', feedback);
        else main.prepend(feedback);
        return;
    }

    const target = app.querySelector('.auth-card') ||
        app.querySelector('.kitchen') ||
        app;
    const heading = target.querySelector('h1, h2');
    if (heading) heading.insertAdjacentElement('afterend', feedback);
    else target.prepend(feedback);
}


async function loadManagerData() {
    if (!state.messDbId) {
        throw new Error('Mess database ID is missing.');
    }

    const financeMonth = getBangladeshMonthString();

    const areaResult = await window.smartMessApi.request('/areas').catch(error => {
        if (error.status === 404) return { blocks: [], floors: [] };
        throw error;
    });

    const [
        memberResult,
        requestResult,
        staffResult,
        paymentResult,
        expenseResult,
        expensePaymentResult,
        menuResult,
        mealPlanResult,
        reportResult,
        mealRecordResult,
        gateEventResult,
        gateAuditResult,
        cleaningDutyResult,
        issueResult,
        mealPriceResult,
        mealWalletResult,
        mealWalletTopupRequestResult,
        mealFoodExpenseResult,
        messFinanceResult

    ] = await Promise.all([
        window.smartMessApi.request(
            `/messes/${state.messDbId}/members`
        ),

        window.smartMessApi.request(
            `/messes/${state.messDbId}/join-requests`
        ),

        window.smartMessApi.request('/staff'),

        window.smartMessApi.request('/rent-payments'),

        window.smartMessApi.request('/expenses'),

        window.smartMessApi.request('/expense-payments'),

        window.smartMessApi.request('/menus'),

        window.smartMessApi.request('/meal-plans'),

        window.smartMessApi.request('/reports'),

        window.smartMessApi.request('/meal-records'),

        window.smartMessApi.request('/gate-events'),

        window.smartMessApi.request('/gate-events/audit'),

        window.smartMessApi.request('/cleaning-duties'),

        window.smartMessApi.request('/issues'),

        window.smartMessApi.request('/meal-prices').catch(error => {
            if (error.status === 404) {
                return { prices: [
                    { meal_type: 'breakfast', price: 30 },
                    { meal_type: 'lunch', price: 50 },
                    { meal_type: 'dinner', price: 40 }
                ] };
            }
            throw error;
        }),

        window.smartMessApi.request('/meal-wallets').catch(error => {
            if (error.status === 404) return { wallets: [] };
            throw error;
        }),

        window.smartMessApi.request('/meal-wallet-topup-requests').catch(error => {
            if (error.status === 404) return { requests: [] };
            throw error;
        }),

        window.smartMessApi.request('/meal-food-expenses').catch(error => {
            if (error.status === 404) return { expenses: [] };
            throw error;
        }),

        window.smartMessApi.request(
            `/mess-finance?month=${encodeURIComponent(financeMonth)}`
        ).catch(error => {
            if (error.status === 404) return { month: financeMonth, history: [] };
            throw error;
        })

    ]);

    const statusLabels = {
        active: 'Active',
        pending: 'Pending',
        removed: 'Removed',
        left: 'Left',
        rejected: 'Rejected'
    };

    state.members = sortNewestFirst(memberResult.members || [], ['joined_at', 'created_at'])
        .filter(member =>
            !['pending', 'rejected'].includes(
                String(member.status).toLowerCase()
            )
        )
        .map(member => [
            member.full_name,
            member.login_id,
            member.room_label || '—',
            Number(member.monthly_rent || 0),
            statusLabels[String(member.status).toLowerCase()] || member.status,
            Number(member.id),
            member.email || '',
            member.phone || '',
            member.joined_at || member.created_at || '',
            member.left_at || '',
            member.block_id ? Number(member.block_id) : '',
            member.block_name || '',
            member.floor_id ? Number(member.floor_id) : '',
            member.floor_name || '',
            Number(member.user_id)
        ]);

    if (!state.members.some(
        member => Number(member[5]) === Number(state.selectedMemberId)
    )) {
        state.selectedMemberId = state.members.length
            ? Number(state.members[0][5])
            : null;
    }

    state.requests = sortNewestFirst(requestResult.requests || [], ['created_at']).map(request => [
        request.full_name,
        request.login_id,
        Number(request.membership_id),
        request.created_at || ''
    ]);

    messBlocks = areaResult.blocks || [];
    messFloors = areaResult.floors || [];
    mealPrices = {
        breakfast: 30,
        lunch: 50,
        dinner: 40,
        ...(Object.fromEntries((mealPriceResult.prices || []).map(item => [
            String(item.meal_type),
            Number(item.price)
        ])))
    };
    mealWallets = mealWalletResult.wallets || [];
    mealWalletTopupRequests = mealWalletTopupRequestResult.requests || [];
    mealFoodExpenses = mealFoodExpenseResult.expenses || [];
    messFinanceData = {
        month: messFinanceResult.month || financeMonth,
        history: Array.isArray(messFinanceResult.history) ? messFinanceResult.history : []
    };
    // Guard accounts assigned to this manager's mess.
    staffMembers = sortNewestFirst(staffResult.staff || [], ['created_at']);


    state.payments = sortNewestFirst(paymentResult.payments || [], ['created_at', 'reviewed_at']).map(payment => {
        const status = String(payment.status).toLowerCase();

        return [
            payment.full_name,
            payment.bill_month,
            Number(payment.amount),
            payment.method,
            payment.transaction_id,
            status.charAt(0).toUpperCase() + status.slice(1),
            Number(payment.id),
            payment.created_at || '',
            payment.login_id || '',
            Number(payment.membership_id)
        ];
    });

    state.expenses = sortNewestFirst(expenseResult.expenses || [], ['created_at', 'bill_month']).map(expense => [
        expense.expense_type,
        Number(expense.amount),
        expense.bill_month,
        Number(expense.allocated_total),
        Number(expense.member_count),
        Number(expense.id),
        expense.created_at || '',
        expense.scope_label || 'Whole mess'
    ]);

    // Per-member shares for monthly expense exports.
    expenseShares = expenseResult.shares || [];

    // Shared bill payment records.
    state.expensePayments = sortNewestFirst(
        expensePaymentResult.payments || [],
        ['created_at', 'reviewed_at']
    ).map(payment => {
        const status = String(payment.status).toLowerCase();

        return [
            payment.full_name,
            payment.login_id,
            payment.bill_month,
            Number(payment.amount),
            payment.method,
            payment.transaction_id,
            status.charAt(0).toUpperCase() + status.slice(1),
            Number(payment.id),
            payment.created_at || ''
        ];
    });

    // Saved daily menus from the database.
    savedMenus = sortNewestFirst(menuResult.menus || [], ['menu_date', 'created_at']);
    weeklyMenuTemplates = [...(menuResult.weekly_templates || [])]
        .sort((a, b) => Number(a.weekday) - Number(b.weekday));

    // Student meal plans from the database.
    mealPlans = mealPlanResult.plans || [];

    // Student meal ratings and comments from the database.
    mealRatings = sortNewestFirst(reportResult.ratings || [], ['created_at', 'meal_date']);

    // Actual meals served.
    actualMealRecords = mealRecordResult.records || [];

    // Real gate entry and exit records.
    gateRecords = sortNewestFirst(gateEventResult.records || [], ['occurred_at']);

    // Manager correction audit history.
    gateAuditLogs = sortNewestFirst(gateAuditResult.audit_logs || [], ['created_at']);

    // Cleaning assignments from the database.
    cleaningDuties = sortNewestFirst(cleaningDutyResult.duties || [], ['created_at', 'duty_date']);

    // Real student reports from the database.
    state.issues = sortNewestFirst(issueResult.issues || [], ['created_at']).map(issue => [
        issue.full_name || 'Student',
        issue.topic || 'Other',
        issue.message || '',
        issue.created_at || '',
        issue.status || 'Open',
        Number(issue.id),
        issue.manager_reply || ''
    ]);


    // Build the dashboard activity feed from real database records.
    const activityItems = [];
    const addActivity = (timestamp, title, detail) => {
        if (!timestamp) return;
        const date = parseApiTimestamp(timestamp);
        if (Number.isNaN(date.getTime())) return;
        activityItems.push({ date, title, detail: String(detail || '') });
    };

    (requestResult.requests || []).forEach(item => {
        addActivity(
            item.created_at,
            'New mess join request',
            `${item.full_name || 'Student'} · ${item.login_id || '—'}`
        );
    });

    (paymentResult.payments || []).forEach(item => {
        const status = String(item.status || 'submitted').toLowerCase();
        addActivity(
            item.reviewed_at || item.created_at,
            status === 'submitted' ? 'Rent payment submitted' : `Rent payment ${status}`,
            `${item.full_name || 'Student'} · ${money(item.amount || 0)}`
        );
    });

    (expensePaymentResult.payments || []).forEach(item => {
        const status = String(item.status || 'submitted').toLowerCase();
        addActivity(
            item.reviewed_at || item.created_at,
            status === 'submitted' ? 'Shared bill payment submitted' : `Shared bill payment ${status}`,
            `${item.full_name || 'Student'} · ${money(item.amount || 0)}`
        );
    });

    (expenseResult.expenses || []).forEach(item => {
        addActivity(
            item.created_at,
            'Shared expense added',
            `${item.expense_type || 'Expense'} · ${money(item.amount || 0)}`
        );
    });

    (issueResult.issues || []).forEach(item => {
        addActivity(
            item.created_at,
            'Student reported a problem',
            `${item.full_name || 'Student'} · ${item.topic || 'Other'}`
        );
    });

    (gateEventResult.records || []).forEach(item => {
        addActivity(
            item.occurred_at,
            `Gate ${String(item.event_type || 'event').toLowerCase()} recorded`,
            `${item.student_name || 'Student'} · ${item.guard_name || 'Guard'}`
        );
    });

    (cleaningDutyResult.duties || []).forEach(item => {
        addActivity(
            item.created_at,
            'Cleaning duty assigned',
            `${item.full_name || 'Student'} · ${item.duty_name || 'Cleaning task'}`
        );
    });

    (mealPlanResult.plans || []).forEach(item => {
        addActivity(
            item.updated_at || item.created_at,
            'Student meal plan updated',
            `${item.full_name || 'Student'} · ${String(item.plan_date || '').slice(0, 10)}`
        );
    });

    (mealRecordResult.records || []).forEach(item => {
        addActivity(
            item.recorded_at || item.updated_at || item.created_at,
            'Actual meal count recorded',
            `${String(item.meal_type || 'Meal')} · ${String(item.meal_date || '').slice(0, 10)} · ${item.actual_count ?? 'Count saved'}`
        );
    });

    recentActivities = activityItems
        .sort((a, b) => b.date.getTime() - a.date.getTime())
        .slice(0, 15);

    // Keep the selected report, or select the first available report.
    if (
        !state.issues.some(
            issue => Number(issue[5]) === Number(state.selectedIssueId)
        )
    ) {
        state.selectedIssueId = state.issues.length
            ? Number(state.issues[0][5])
            : null;
    }

    state.activeMembers = state.members.filter(
        member => member[4] === 'Active'
    ).length;

    console.log('Members:', state.members);
    console.log('Rent payments:', state.payments);
    console.log('Shared expenses:', state.expenses);
    console.log('Shared bill payments:', state.expensePayments);
}


function clearManagerMessData() {
    state.messDbId = null;
    state.mess = 'No mess selected';
    state.messId = '—';
    state.messCapacity = 0;
    state.messAddress = '';
    state.messLatitude = '';
    state.messLongitude = '';
    state.activeMembers = 0;
    state.members = [];
    state.requests = [];
    state.payments = [];
    state.expenses = [];
    state.expensePayments = [];
    state.duties = [];
    state.issues = [];
    state.movement = [];
    state.menu = { breakfast: '', lunch: '', dinner: '' };
    state.selectedMemberId = null;
    state.editingRentMemberId = null;
    state.confirmRemoveMemberId = null;
    state.selectedIssueId = null;
    state.issueFilter = 'All';

    expenseShares = [];
    messBlocks = [];
    messFloors = [];
    savedMenus = [];
    weeklyMenuTemplates = [];
    mealPlans = [];
    mealPrices = { breakfast: 30, lunch: 50, dinner: 40 };
    mealWallets = [];
    mealWalletTopupRequests = [];
    mealFoodExpenses = [];
    messFinanceData = { month: getLocalDateString().slice(0, 7), history: [] };
    mealServingRoster = [];
    mealServingConfirmation = null;
    staffMembers = [];
    mealRatings = [];
    expandedMealRatingDates.clear();
    expandedMealRatingComments.clear();
    actualMealRecords = [];
    gateRecords = [];
    gateAuditLogs = [];
    cleaningDuties = [];
    recentActivities = [];
    expandedDataLists.clear();
    locationEditMemberId = null;
    locationEditBlockId = '';
    locationEditFloorId = '';
    expenseScopeType = 'mess';
    expenseBlockId = '';
    expenseFloorId = '';
    cleaningScopeType = 'mess';
    cleaningBlockId = '';
    cleaningFloorId = '';
    selectedTemplateDay = new Date().getDay();
    mealServingDate = getLocalDateString();
    mealServingType = 'breakfast';
    receiptScanDraft = null;
}


let managerGoogleMapsPromise = null;

async function ensureManagerGoogleMapsLoaded() {
    if (!managerGoogleMapsPromise) {
        managerGoogleMapsPromise = (async () => {
            if (!window.google?.maps?.importLibrary) {
                const config = await window.smartMessApi.request('/maps/config');
                const apiKey = String(config.maps_api_key || '').trim();
                if (!apiKey) {
                    throw new Error('Google Maps is not configured yet. Add GOOGLE_MAPS_WEB_API_KEY to the Railway API service.');
                }
                await new Promise((resolve, reject) => {
                    const script = document.createElement('script');
                    script.src = 'https://maps.googleapis.com/maps/api/js?key='
                        + encodeURIComponent(apiKey) + '&v=weekly';
                    script.async = true;
                    script.defer = true;
                    script.onload = resolve;
                    script.onerror = () => reject(new Error('Google Maps could not load. Check the web API key and enabled APIs.'));
                    document.head.appendChild(script);
                });
            }
            await Promise.all([
                window.google.maps.importLibrary('maps'),
                window.google.maps.importLibrary('places')
            ]);
        })().catch(error => {
            managerGoogleMapsPromise = null;
            throw error;
        });
    }
    return managerGoogleMapsPromise;
}

async function openManagerMessLocationPicker(formId) {
    const form = document.getElementById(formId);
    if (!form) return;

    const latitudeInput = form.querySelector('[name="latitude"]');
    const longitudeInput = form.querySelector('[name="longitude"]');
    const addressInput = form.querySelector('[name="address"]');
    if (!latitudeInput || !longitudeInput) {
        notice('The location fields could not be found. Refresh the page and try again.');
        return;
    }

    const startingLatitude = Number(latitudeInput.value);
    const startingLongitude = Number(longitudeInput.value);
    const hasStartingPoint = latitudeInput.value.trim() !== ''
        && longitudeInput.value.trim() !== ''
        && Number.isFinite(startingLatitude)
        && Number.isFinite(startingLongitude);
    const startingPoint = hasStartingPoint
        ? { lat: startingLatitude, lng: startingLongitude }
        : { lat: 23.8103, lng: 90.4125 };

    const overlay = document.createElement('div');
    overlay.className = 'location-map-overlay';
    overlay.innerHTML =
        '<section class="location-map-dialog" role="dialog" aria-modal="true" aria-label="Choose mess location">' +
          '<header class="location-map-header"><div><h2>Choose mess location</h2>' +
          '<p>Search for a place, then move or tap the pin to mark the exact spot.</p></div>' +
          '<button type="button" class="location-map-close" aria-label="Close map">×</button></header>' +
          '<div class="location-map-search" id="managerMapSearch"></div>' +
          '<div class="location-map-canvas" id="managerLocationMap"></div>' +
          '<footer class="location-map-footer"><span id="managerMapCoordinates">Move the map pin to the mess location.</span>' +
          '<div><button type="button" class="btn outline" data-map-cancel>Cancel</button>' +
          '<button type="button" class="btn" data-map-confirm>Use this location</button></div></footer>' +
        '</section>';
    document.body.appendChild(overlay);

    const close = () => overlay.remove();
    overlay.querySelector('.location-map-close').addEventListener('click', close);
    overlay.querySelector('[data-map-cancel]').addEventListener('click', close);
    overlay.addEventListener('click', event => {
        if (event.target === overlay) close();
    });

    try {
        await ensureManagerGoogleMapsLoaded();
        if (!overlay.isConnected) return;

        const { Map } = await window.google.maps.importLibrary('maps');
        const { PlaceAutocompleteElement } = await window.google.maps.importLibrary('places');
        const mapElement = overlay.querySelector('#managerLocationMap');
        const searchElement = overlay.querySelector('#managerMapSearch');
        const coordinatesLabel = overlay.querySelector('#managerMapCoordinates');

        const map = new Map(mapElement, {
            center: startingPoint,
            zoom: hasStartingPoint ? 16 : 13,
            mapTypeControl: false,
            streetViewControl: false,
            fullscreenControl: true,
            clickableIcons: false
        });
        const marker = new window.google.maps.Marker({
            map: map,
            position: startingPoint,
            draggable: true,
            title: 'Selected mess location'
        });

        let selectedAddress = addressInput?.value?.trim() || '';
        const updateCoordinates = () => {
            const position = marker.getPosition();
            if (!position) return;
            coordinatesLabel.textContent =
                position.lat().toFixed(6) + ', ' + position.lng().toFixed(6);
        };
        map.addListener('click', event => {
            if (!event.latLng) return;
            marker.setPosition(event.latLng);
            selectedAddress = '';
            updateCoordinates();
        });
        marker.addListener('dragend', updateCoordinates);
        updateCoordinates();

        const autocomplete = new PlaceAutocompleteElement();
        autocomplete.placeholder = 'Search a place, area, road or address';
        autocomplete.includedRegionCodes = ['bd'];
        searchElement.appendChild(autocomplete);
        autocomplete.addEventListener('gmp-select', async event => {
            try {
                const place = event.placePrediction.toPlace();
                await place.fetchFields({
                    fields: ['displayName', 'formattedAddress', 'location']
                });
                if (!place.location) {
                    notice('Google Maps did not return a pin for that place. Try another result or tap the map.');
                    return;
                }
                map.setCenter(place.location);
                map.setZoom(17);
                marker.setPosition(place.location);
                selectedAddress = place.formattedAddress || place.displayName || '';
                updateCoordinates();
            } catch (error) {
                notice('Could not select that place: ' + (error.message || error));
            }
        });

        overlay.querySelector('[data-map-confirm]').addEventListener('click', () => {
            const position = marker.getPosition();
            if (!position) {
                notice('Choose a location on the map first.');
                return;
            }
            latitudeInput.value = position.lat().toFixed(7);
            longitudeInput.value = position.lng().toFixed(7);
            if (addressInput && selectedAddress) addressInput.value = selectedAddress;
            close();
            notice('Map location added. Save the mess form to apply the location.');
        });
    } catch (error) {
        close();
        notice(error.message || 'Could not open Google Maps.');
    }
}

async function loadManagerMess(preferredMessId = null) {
    const listResult = await window.smartMessApi.request('/my-messes');
    state.messes = Array.isArray(listResult.messes) ? listResult.messes : [];

    const preferredId = Number(preferredMessId || 0);
    const savedId = Number(localStorage.getItem('smartmess_selected_mess_id') || 0);
    const selected = state.messes.find(mess => Number(mess.id) === preferredId)
        || state.messes.find(mess => Number(mess.id) === savedId)
        || state.messes[0]
        || null;

    if (!selected) {
        window.smartMessApi.setMessContext(null);
        clearManagerMessData();
        state.mess = 'No mess created yet';
        return false;
    }

    window.smartMessApi.setMessContext(Number(selected.id));
    clearManagerMessData();

    try {
        const result = await window.smartMessApi.request('/my-mess');
        const mess = result.mess;
        if (!mess || Number(mess.id) !== Number(selected.id)) {
            throw new Error('The server returned a different mess than the selected mess.');
        }

        state.messDbId = Number(mess.id);
        state.mess = mess.name;
        state.messId = mess.mess_code;
        state.messCapacity = Number(mess.capacity);
        state.messAddress = mess.address || '';
        state.messLatitude = mess.latitude ?? '';
        state.messLongitude = mess.longitude ?? '';

        await loadManagerData();

        const index = state.messes.findIndex(item => Number(item.id) === Number(mess.id));
        if (index >= 0) {
            state.messes[index] = {
                ...state.messes[index],
                name: mess.name,
                mess_code: mess.mess_code,
                address: mess.address,
                latitude: mess.latitude,
                longitude: mess.longitude,
                capacity: mess.capacity,
                active_members: state.activeMembers
            };
        }
        return true;
    } catch (error) {
        clearManagerMessData();
        throw error;
    }
}

async function switchManagerMess(messId) {
    const targetId = Number(messId);
    const target = state.messes.find(mess => Number(mess.id) === targetId);
    if (!target) {
        notice('That mess is not available under your manager account.');
        render();
        return;
    }
    if (targetId === Number(state.messDbId)) return;

    const previousId = state.messDbId;
    window.smartMessApi.setMessContext(targetId);
    try {
        await loadManagerMess(targetId);
        render();
        notice('Now managing ' + target.name + ' (' + target.mess_code + ').');
    } catch (error) {
        if (previousId) {
            window.smartMessApi.setMessContext(previousId);
            try {
                await loadManagerMess(previousId);
            } catch (restoreError) {
                console.error('Could not restore the previous mess context:', restoreError);
            }
        } else {
            window.smartMessApi.setMessContext(null);
        }
        render();
        notice('Could not switch mess: ' + error.message);
    }
}

function renderSessionRestoreError(error) {
    app.innerHTML = `
        <div class="auth-shell">
            <section class="auth-brand">
                <div style="font-weight:800">SmartMess <span style="color:#8ed8bd">AI</span></div>
                <div style="margin-top:auto">
                    <h1>Manager portal</h1>
                    <p>Your manager session is saved, but the dashboard could not load its required data.</p>
                </div>
                <small>Students and guards use the mobile app.</small>
            </section>
            <section class="auth-form-area">
                <div class="auth-card">
                    <h2>Dashboard unavailable</h2>
                    <p class="subtle">Your login was accepted, but the dashboard data could not be loaded. Check the server status and try again. Your saved login will be kept.</p>
                    <p class="subtle">${esc(error?.message || 'Connection error')}</p>
                    <button class="btn" type="button" data-action="retry-session" style="width:100%">
                        Try again
                    </button>
                    <button class="btn outline" type="button" data-action="switch-account" style="width:100%;margin-top:10px">
                        Use another account
                    </button>
                </div>
            </section>
        </div>
    `;
}

async function restoreManagerSession() {
    const savedToken = localStorage.getItem('smartmess_api_token');

    if (!savedToken) {
        const requestedPage = managerPageFromPath(window.location.pathname);
        state.page = managerAuthPages.has(requestedPage) ? requestedPage : 'login';
        render();
        return;
    }

    // Keep the transition silent; validate the saved session in the background.
    app.innerHTML = `
        <div role="status" aria-label="Loading manager portal"
             style="min-height:100vh;display:grid;place-items:center">
            <span style="width:28px;height:28px;border:3px solid #e6ece9;border-top-color:#0d352b;border-radius:50%;animation:smartMessSessionSpin .8s linear infinite"></span>
        </div>
        <style>@keyframes smartMessSessionSpin { to { transform: rotate(360deg); } }</style>
    `;

    try {
        // Verify the saved token with the backend before opening the dashboard.
        const result = await window.smartMessApi.request('/me');
        const user = result.user;

        if (!user || user.role !== 'manager') {
            const error = new Error('This session does not belong to a manager account.');
            error.status = 403;
            throw error;
        }

        localStorage.setItem('smartmess_user', JSON.stringify(user));
        state.manager = user.full_name || '';

        const hasMess = await loadManagerMess();
        const requestedPage = managerPageFromPath(window.location.pathname);
        const requestedManagerPage = isManagerContentPage(requestedPage)
            ? requestedPage
            : null;
        state.page = hasMess
            ? (requestedManagerPage || savedManagerPage())
            : 'Manage mess';

        if (hasMess) {
            localStorage.setItem('smartmess_manager_page', state.page);
        } else {
            localStorage.setItem('smartmess_manager_page', 'Manage mess');
        }

        render();

    } catch (error) {
        if (error.status === 401 || error.status === 403) {
            // Clear only a token that the API has confirmed is invalid or not a manager session.
            window.smartMessApi.setToken(null);
            localStorage.removeItem('smartmess_user');
            localStorage.removeItem('smartmess_manager_page');
            state.page = 'login';
            render();
            return;
        }

        // Keep the stored token if the API is temporarily unreachable.
        renderSessionRestoreError(error);
    }
}

app.addEventListener('click', async e => {
    const pageButton = e.target.closest('[data-page]');
    if (pageButton) {
        e.preventDefault();
        state.page = pageButton.dataset.page === 'signup'
            ? 'signup'
            : pageButton.dataset.page === 'login'
                ? 'login'
                : pageButton.dataset.page;
        pushManagerPageUrl(state.page);

        // Refresh the manager's profile whenever Account settings is opened.
        if (state.page === 'account' && window.smartMessApi && localStorage.getItem('smartmess_api_token')) {
            try {
                const profile = await window.smartMessApi.request('/me');
                if (profile.user) {
                    localStorage.setItem('smartmess_user', JSON.stringify(profile.user));
                    state.manager = profile.user.full_name || '';
                }
            } catch (error) {
                console.warn('Could not refresh manager profile:', error);
            }
        }

        if (pages.includes(state.page) && localStorage.getItem('smartmess_api_token')) {
            localStorage.setItem('smartmess_manager_page', state.page);
        }
        render();
        return;
    }

    const a = e.target.closest('[data-action]');
    if (!a) return;
    const action = a.dataset.action;

    if (action.startsWith('reset-guard-password-')) {
        const staffRecordId = Number(action.slice('reset-guard-password-'.length));
        const password = window.prompt('Enter the new guard password (at least 8 characters):');
        if (password === null) return;
        if (password.length < 8) { notice('Password must contain at least 8 characters.'); return; }
        try { await window.smartMessApi.request('/staff/' + staffRecordId + '/password', { method: 'PUT', body: { new_password: password } }); notice('Guard password updated. The guard must log in again.'); }
        catch (error) { notice('Could not update guard password: ' + error.message); }
        return;
    }
    if (action.startsWith('remove-guard-')) {
        const staffRecordId = Number(action.slice('remove-guard-'.length));
        if (!window.confirm('Remove this guard from the selected mess? Historical entry/exit records will be preserved.')) return;
        try { await window.smartMessApi.request('/staff/' + staffRecordId, { method: 'DELETE' }); await loadManagerData(); render(); notice('Guard removed. Historical entry/exit records were preserved.'); }
        catch (error) { notice('Could not remove guard: ' + error.message); }
        return;
    }

    if (action === 'choose-mess-location') {
        await openManagerMessLocationPicker(a.dataset.formId || 'messSettingsForm');
        return;
    }

    if (action === 'capture-mess-location') {
        const targetForm = document.getElementById(a.dataset.formId || 'messSettingsForm');
        const latitudeInput = targetForm?.querySelector('[name="latitude"]');
        const longitudeInput = targetForm?.querySelector('[name="longitude"]');
        if (!latitudeInput || !longitudeInput) return;

        if (!window.isSecureContext || !navigator.geolocation) {
            notice('Location access requires a supported browser and a secure HTTPS connection.');
            return;
        }

        const previousLabel = a.textContent;
        a.disabled = true;
        a.textContent = 'Getting location...';

        navigator.geolocation.getCurrentPosition(
            position => {
                latitudeInput.value = position.coords.latitude.toFixed(7);
                longitudeInput.value = position.coords.longitude.toFixed(7);
                a.disabled = false;
                a.textContent = previousLabel;
                notice('Coordinates added. Save mess changes to make this location available to students.');
            },
            error => {
                a.disabled = false;
                a.textContent = previousLabel;
                const message = error.code === 1
                    ? 'Location permission was denied. Allow location access in your browser settings or enter coordinates manually.'
                    : error.code === 3
                        ? 'Could not get your location in time. Try again or enter coordinates manually.'
                        : 'Could not get your current location. Check that device location services are enabled.';
                notice(message);
            },
            { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 }
        );
        return;
    }
    const switchMessAction = action.match(/^switch-mess-(\d+)$/);
    if (switchMessAction) {
        await switchManagerMess(Number(switchMessAction[1]));
        return;
    }
const seeMoreAction = action.match(/^toggle-see-more-([a-z0-9-]+)$/);
if (seeMoreAction) {
    const listKey = seeMoreAction[1];
    if (expandedDataLists.has(listKey)) expandedDataLists.delete(listKey);
    else expandedDataLists.add(listKey);
    render();
    return;
}
const mealRatingDateAction = action.match(/^toggle-meal-rating-date-(\d{4}-\d{2}-\d{2})$/);
if (mealRatingDateAction) {
    const date = mealRatingDateAction[1];
    if (expandedMealRatingDates.has(date)) expandedMealRatingDates.delete(date);
    else expandedMealRatingDates.add(date);
    render();
    return;
}
const mealRatingCommentsAction = action.match(/^toggle-meal-rating-comments-(\d{4}-\d{2}-\d{2})-(breakfast|lunch|dinner)$/);
if (mealRatingCommentsAction) {
    const key = mealRatingCommentsAction[1] + ':' + mealRatingCommentsAction[2];
    if (expandedMealRatingComments.has(key)) expandedMealRatingComments.delete(key);
    else expandedMealRatingComments.add(key);
    render();
    return;
}
if (action === 'forgot-password') { state.page = 'forgot'; render(); return; }
if (action === 'back-to-login' || action === 'cancel-contact-change') { securityFlow.challengeId = null; state.page = action === 'back-to-login' ? 'login' : 'account'; render(); return; }
const exportActions = {
     'export-Rent report': 'rent',
     'export-Expense report': 'expense',
     'export-Meal report': 'meal',
     'export-Entry / exit report': 'movement'
 };
 if (Object.prototype.hasOwnProperty.call(exportActions, action)) {
     downloadMonthlyReport(exportActions[action], reportMonth);
     return;
 }
 if (action === 'export-Meal Finance') {
     try { await downloadMealFinanceReport(reportMonth); }
     catch (error) { notice('Could not download Meal Finance report: ' + error.message); }
     return;
 }
 if (action === 'export-Mess Finance') {
     try { await downloadMessFinanceReport(reportMonth); }
     catch (error) { notice('Could not download Mess Finance report: ' + error.message); }
     return;
 }
 if (action === 'retry-session') {
    await restoreManagerSession();
    return;
}
if (action === 'switch-account') {
    window.smartMessApi.setToken(null);
    localStorage.removeItem('smartmess_user');
    localStorage.removeItem('smartmess_manager_page');
    state.page = 'login';
    render();
    return;
}
if (action === 'logout') {
    try {
        // Invalidate this token on the server before clearing the browser session.
        await window.smartMessApi.request(
            '/auth/logout',
            { method: 'POST' }
        );
    } catch (error) {
        // Even if the network is unavailable, always clear the local session.
        console.warn('Server logout could not be completed:', error);
    } finally {
        window.smartMessApi.setToken(null);
        localStorage.removeItem('smartmess_user');
        localStorage.removeItem('smartmess_manager_page');
        window.location.reload();
    }

    return;
}

let m = action.match(/^(approve|reject)-request-(\d+)$/);

if (m) {
    const index = Number(m[2]);
    const request = state.requests[index];

    if (!request) {
        notice('Join request not found.');
        return;
    }

    try {
        await window.smartMessApi.request(
            `/join-requests/${request[2]}/review`,
            {
                method: 'POST',
                body: {
                    decision: m[1]
                }
            }
        );

        await loadManagerData();

        render();

        notice(
            m[1] === 'approve'
                ? 'Student successfully approved!'
                : 'Join request rejected.'
        );

    } catch (error) {
        notice('Request failed: ' + error.message);
    }

    return;
}

m = action.match(/^(approve|reject)-payment-(\d+)$/);

if (m) {
    const actionType = m[1];
    const paymentId = Number(m[2]);

    // Find the payment using its actual database ID.
    // The fallback supports the older dashboard button.
    const payment =
        state.payments.find(
            p => Number(p[6]) === paymentId
        ) ||
        state.payments.filter(
            p => p[5] === 'Submitted'
        )[paymentId];

    if (!payment) {
        notice('Payment record not found.');
        return;
    }

    try {
        await window.smartMessApi.request(
            `/rent-payments/${Number(payment[6])}/review`,
            {
                method: 'POST',
                body: {
                    decision: actionType === 'approve'
                        ? 'approved'
                        : 'rejected'
                }
            }
        );

        // Fetch the latest database records.
        await loadManagerData();

        render();

        notice(
            actionType === 'approve'
                ? 'Payment approved successfully!'
                : 'Payment rejected successfully.'
        );

    } catch (error) {
        notice('Payment review failed: ' + error.message);
    }

    return;
}

m = action.match(/^select-member-(\d+)$/);

if (m) {
    const membershipId = Number(m[1]);
    if (state.members.some(member => Number(member[5]) === membershipId)) {
        state.selectedMemberId = membershipId;
        render();
    }
    return;
}

m = action.match(/^edit-rent-(\d+)$/);

if (m) {
    const index = Number(m[1]);
    const member = state.members[index];
    if (!member) return;

    state.selectedMemberId = Number(member[5]);
    state.editingRentMemberId = Number(member[5]);
    state.confirmRemoveMemberId = null;
    render();
    return;
}


m = action.match(/^(approve|reject)-expense-payment-(\d+)$/);

if (m) {
    const decision = m[1];
    const paymentId = Number(m[2]);

    const payment = (state.expensePayments || []).find(
        p => Number(p[7]) === paymentId
    );

    if (!payment) {
        notice('Shared bill payment not found.');
        return;
    }

    if (payment[6] !== 'Submitted') {
        notice('This payment has already been reviewed.');
        return;
    }

    try {
        await window.smartMessApi.request(
            `/expense-payments/${paymentId}/review`,
            {
                method: 'POST',
                body: {
                    decision: decision === 'approve'
                        ? 'approved'
                        : 'rejected'
                }
            }
        );

        await loadManagerData();

        render();

        notice(
            decision === 'approve'
                ? 'Shared bill payment approved!'
                : 'Shared bill payment rejected.'
        );

    } catch (error) {
        notice('Could not review payment: ' + error.message);
    }

    return;
}


m = action.match(/^(approve|reject)-meal-topup-(\d+)$/);

if (m) {
    const decision = m[1] === 'approve' ? 'approved' : 'rejected';
    const requestId = Number(m[2]);
    const topupRequest = mealWalletTopupRequests.find(
        item => Number(item.id) === requestId
    );

    if (!topupRequest || topupRequest.status !== 'pending') {
        notice('This top-up request is no longer pending.');
        return;
    }

    try {
        const result = await window.smartMessApi.request(
            `/meal-wallet-topup-requests/${requestId}/review`,
            {
                method: 'POST',
                body: { decision }
            }
        );
        await loadManagerData();
        render();
        notice(
            decision === 'approved'
                ? `Top-up approved. New student balance: ${money(result.new_balance)}.`
                : 'Top-up request rejected. The student wallet was not changed.'
        );
    } catch (error) {
        notice('Could not review top-up request: ' + error.message);
    }
    return;
}


m = action.match(/^remove-member-(\d+)$/);

if (m) {
    const index = Number(m[1]);
    const member = state.members[index];
    if (!member) return;

    state.selectedMemberId = Number(member[5]);
    state.confirmRemoveMemberId = Number(member[5]);
    state.editingRentMemberId = null;
    render();
    return;
}

if (action === 'cancel-edit-rent') {
    state.editingRentMemberId = null;
    render();
    return;
}

if (action === 'cancel-remove-member') {
    state.confirmRemoveMemberId = null;
    render();
    return;
}

m = action.match(/^confirm-remove-member-(\d+)$/);

if (m) {
    const membershipId = Number(m[1]);
    const member = state.members.find(item => Number(item[5]) === membershipId);
    if (!member) {
        notice('Member record not found.');
        return;
    }

    try {
        await window.smartMessApi.request(
            `/members/${membershipId}/remove`,
            { method: 'POST' }
        );

        await loadManagerData();
        state.confirmRemoveMemberId = null;
        state.editingRentMemberId = null;
        state.selectedMemberId = null;
        render();
        notice('Student successfully removed from the mess.');
    } catch (error) {
        notice('Could not remove student: ' + error.message);
    }

    return;
}

m = action.match(/^select-issue-(\d+)$/);

if (m) {
    state.selectedIssueId = Number(m[1]);
    render();
    return;
}

if (action === 'issue-open') {
    state.issueFilter = 'Open';
    render();
    return;
}

if (action === 'issue-all') {
    state.issueFilter = 'All';
    render();
    return;
}
}); // End the manager dashboard click-event handler.

app.addEventListener('click', e => {
  const clearButton = e.target.closest('[data-action="receipt-scan-clear"]');
  if (!clearButton) return;
  receiptScanDraft = null;
  receiptScanPreviewUrl = '';
  render();
});

app.addEventListener('submit', async e => {
  e.preventDefault();

  const form = e.target;
  const data = Object.fromEntries(new FormData(form).entries());

  // Check that the API helper is loaded.
  // Check that the API helper is loaded.
  if (!window.smartMessApi) {
    notice('API helper was not loaded. Please refresh the page.');
    return;
  }


  if (form.id === 'forgotPasswordForm') {
    securityFlow.identity = data.identity.trim();
    securityFlow.contactType = 'email';
    try {
      const result = await window.smartMessApi.request('/auth/forgot-password', {
        method: 'POST',
        body: { identity: securityFlow.identity, method: 'email' }
      });
      securityFlow.challengeId = result.challenge_id;
      state.page = 'reset-password';
      render();
      notice(result.message || 'If the account details match, a verification code has been sent.');
    } catch (error) {
      notice('Could not request password reset: ' + error.message);
    }
    return;
  }

  if (form.id === 'resetPasswordForm') {
    try {
      await window.smartMessApi.request('/auth/reset-password', {
        method: 'POST',
        body: { challenge_id: securityFlow.challengeId, otp: data.otp.trim(), new_password: data.new_password }
      });
      securityFlow.challengeId = null;
      securityFlow.identity = '';
      state.page = 'login';
      render();
      notice('Password reset successfully. Log in with your new password.');
    } catch (error) {
      notice('Could not reset password: ' + error.message);
    }
    return;
  }

  if (form.id === 'verifyRegistrationForm') {
    try {
      const result = await window.smartMessApi.request('/auth/verify-registration', {
        method: 'POST',
        body: { challenge_id: securityFlow.challengeId, otp: data.otp.trim() }
      });
      window.smartMessApi.setToken(result.token);
      localStorage.setItem('smartmess_user', JSON.stringify(result.user));
      state.manager = result.user.full_name;
      securityFlow.challengeId = null;
      const hasMess = await loadManagerMess();
      state.page = hasMess ? 'Dashboard' : 'Manage mess';
      localStorage.setItem('smartmess_manager_page', state.page);
      render();
      notice(hasMess ? 'Manager account verified successfully.' : 'Account verified. Create your mess to get started.');
    } catch (error) {
      notice('Could not verify account: ' + error.message);
    }
    return;
  }

  if (form.id === 'updateManagerProfileForm') {
    const fullName = String(data.full_name || '').trim();
    if (!fullName) {
      notice('Please enter your full name.');
      return;
    }
    try {
      await window.smartMessApi.request('/me', {
        method: 'PUT',
        body: { full_name: fullName }
      });
      const profile = await window.smartMessApi.request('/me');
      localStorage.setItem('smartmess_user', JSON.stringify(profile.user));
      state.manager = profile.user.full_name || '';
      render();
      notice('Personal details updated successfully.');
    } catch (error) {
      notice('Could not update personal details: ' + error.message);
    }
    return;
  }

  if (form.id === 'changeManagerPasswordForm') {
    if (data.new_password !== data.confirm_password) {
      notice('The new password and confirmation do not match.');
      return;
    }
    try {
      const result = await window.smartMessApi.request('/me/change-password', {
        method: 'POST',
        body: {
          current_password: data.current_password,
          new_password: data.new_password
        }
      });
      form.reset();
      notice(result.message || 'Password changed successfully.');
    } catch (error) {
      notice('Could not change password: ' + error.message);
    }
    return;
  }

  if (form.id === 'updateManagerPhoneForm') {
    try {
      await window.smartMessApi.request('/me/contact/phone', {
        method: 'POST',
        body: { value: String(data.value || '').trim() }
      });
      const profile = await window.smartMessApi.request('/me');
      localStorage.setItem('smartmess_user', JSON.stringify(profile.user));
      render();
      notice('Phone number saved without verification. It cannot be used for login or account recovery.');
    } catch (error) {
      notice('Could not save phone number: ' + error.message);
    }
    return;
  }

  if (form.id === 'changeContactForm') {
    const type = 'email';
    try {
      const result = await window.smartMessApi.request('/me/contact/request', {
        method: 'POST',
        body: { contact_type: type, value: data.value.trim() }
      });
      securityFlow.challengeId = result.challenge_id;
      securityFlow.contactType = 'email';
      securityFlow.maskedDestination = result.masked_destination || '';
      render();
      notice('Verification code sent to the new email address.');
    } catch (error) {
      notice('Could not send verification code: ' + error.message);
    }
    return;
  }

  if (form.id === 'verifyContactForm') {
    try {
      await window.smartMessApi.request('/me/contact/verify', {
        method: 'POST',
        body: { contact_type: securityFlow.contactType, challenge_id: securityFlow.challengeId, otp: data.otp.trim() }
      });
      const profile = await window.smartMessApi.request('/me');
      localStorage.setItem('smartmess_user', JSON.stringify(profile.user));
      securityFlow.challengeId = null;
      render();
      notice('Email address updated and verified.');
    } catch (error) {
      notice('Could not verify contact: ' + error.message);
    }
    return;
  }

  if (form.id === 'receiptScanForm') {
    const fileInput = form.querySelector('input[name="receipt_image"]');
    const file = fileInput && fileInput.files ? fileInput.files[0] : null;
    if (!file) {
      notice('Please choose a receipt image first.');
      return;
    }
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
      notice('Please upload a JPG, PNG or WEBP image.');
      return;
    }
    if (file.size < 1 || file.size > 5 * 1024 * 1024) {
      notice('Receipt image must be smaller than 5 MB.');
      return;
    }

    try {
      const dataUrl = await new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(String(reader.result || ''));
        reader.onerror = () => reject(new Error('Could not read the selected image.'));
        reader.readAsDataURL(file);
      });
      const base64 = dataUrl.includes(',') ? dataUrl.slice(dataUrl.indexOf(',') + 1) : '';
      if (!base64) throw new Error('Could not prepare the receipt image.');

      notice('Scanning receipt. Please review the extracted fields before saving.');
      const result = await window.smartMessApi.request('/receipt-scan', {
        method: 'POST',
        body: { image_base64: base64, mime_type: file.type }
      });
      receiptScanDraft = {
        ...result,
        receipt_filename: file.name
      };
      receiptScanPreviewUrl = dataUrl;
      render();
      notice('Receipt scanned. Please check and correct the extracted details, then confirm.');
    } catch (error) {
      notice('Could not scan receipt: ' + error.message);
    }
    return;
  }

  if (form.id === 'mealFoodExpenseForm') {
    const amount = Number(data.amount);
    const purchaseDate = String(data.purchase_date || '').trim();
    if (!/^\d{4}-\d{2}-\d{2}$/.test(purchaseDate) ||
        !Number.isFinite(amount) || amount <= 0 || amount > 100000000) {
      notice('Please check the purchase date and total amount.');
      return;
    }

    try {
      await window.smartMessApi.request('/meal-food-expenses', {
        method: 'POST',
        body: {
          purchase_date: purchaseDate,
          merchant: String(data.merchant || '').trim(),
          amount,
          items_text: String(data.items_text || '').trim(),
          ocr_text: String(data.ocr_text || '').trim(),
          receipt_filename: String(data.receipt_filename || '').trim()
        }
      });
      receiptScanDraft = null;
      receiptScanPreviewUrl = '';
      await loadManagerData();
      render();
      notice('Food purchase cost saved to Meal Finance.');
    } catch (error) {
      notice('Could not save food purchase: ' + error.message);
    }
    return;
  }


  // Load the prepaid student roster for a selected meal.
  if (form.id === 'mealServingLookupForm') {
    const mealDate = String(data.meal_date || '').trim();
    const mealType = String(data.meal_type || '').trim();
    if (!/^\d{4}-\d{2}-\d{2}$/.test(mealDate) ||
        !['breakfast', 'lunch', 'dinner'].includes(mealType)) {
      notice('Please select a valid date and meal.');
      return;
    }

    try {
      const result = await window.smartMessApi.request(
        `/meal-reservations?meal_date=${encodeURIComponent(mealDate)}&meal_type=${encodeURIComponent(mealType)}`
      );
      mealServingDate = mealDate;
      mealServingType = mealType;
      mealServingRoster = result.reservations || [];
      mealServingConfirmation = result.confirmation || null;
      render();
      notice('Meal reservation list loaded successfully.');
    } catch (error) {
      notice('Could not load meal reservations: ' + error.message);
    }
    return;
  }

  // Finalize one meal: charge checked students and release unchecked reservations.
  if (form.id === 'mealServingConfirmForm') {
    const formData = new FormData(form);
    const mealDate = String(formData.get('meal_date') || '');
    const mealType = String(formData.get('meal_type') || '');
    const servedMembers = formData.getAll('served_members').map(value => Number(value));

    let result;
    try {
      result = await window.smartMessApi.request(
        '/meal-reservations/confirm',
        {
          method: 'POST',
          body: {
            meal_date: mealDate,
            meal_type: mealType,
            served_members: servedMembers
          }
        }
      );
    } catch (error) {
      notice('Could not confirm meal servings: ' + error.message);
      return;
    }

    // The POST succeeded. Keep that success separate from any later page-refresh
    // failure so the manager is never told to retry an already completed charge.
    mealServingDate = mealDate;
    mealServingType = mealType;
    let refreshError = null;

    try {
      await loadManagerData();
    } catch (error) {
      refreshError = error;
    }

    try {
      const refreshed = await window.smartMessApi.request(
        `/meal-reservations?meal_date=${encodeURIComponent(mealDate)}&meal_type=${encodeURIComponent(mealType)}`
      );
      mealServingRoster = refreshed.reservations || [];
      mealServingConfirmation = refreshed.confirmation || null;
    } catch (error) {
      refreshError = refreshError
        ? new Error(`${refreshError.message}; reservation refresh also failed: ${error.message}`)
        : error;
      mealServingConfirmation = {
        meal_date: mealDate,
        meal_type: mealType,
        served_count: result.served_count
      };
    }

    render();
    const successMessage =
      `${result.served_count} ${mealType} serving(s) confirmed. ` +
      `Total student charges: ${money(result.total_charged)}. Unserved reservations were released.`;

    notice(
      refreshError
        ? `${successMessage} The confirmation succeeded, but the page could not fully refresh. Reload the page. Refresh error: ${refreshError.message}`
        : successMessage
    );
    return;
  }

  // Save a member's monthly rent from the inline editor.
  if (form.id === 'rentForm') {
    const membershipId = Number(data.membership_id);
    const amount = Number(data.monthly_rent);

    if (!Number.isInteger(membershipId) || membershipId <= 0) {
      notice('Please select a valid student.');
      return;
    }

    if (!Number.isFinite(amount) || amount < 0) {
      notice('Please enter a valid rent amount.');
      return;
    }

    try {
      await window.smartMessApi.request(
        `/members/${membershipId}/rent`,
        {
          method: 'POST',
          body: { monthly_rent: amount }
        }
      );

      await loadManagerData();
      state.selectedMemberId = membershipId;
      state.editingRentMemberId = null;
      render();
      notice('Student rent updated successfully!');
    } catch (error) {
      notice('Could not update rent: ' + error.message);
    }

    return;
  }

  // Create a security guard account only.
  if (form.id === 'managerNoticeForm') {
      const targetType = String(data.target_type || '');
      const payload = { title: String(data.title || '').trim(), body: String(data.body || '').trim(), target_type: targetType };
      if (targetType === 'floor') payload.floor_id = Number(data.floor_id);
      if (targetType === 'block') payload.block_id = Number(data.block_id);
      if (targetType === 'individual_student') payload.student_id = Number(data.student_id);
      try {
          const result = await window.smartMessApi.request('/notices', { method: 'POST', body: payload });
          render();
          notice(
              'Notice saved for ' + Number(result.recipients_count || 0) + ' student(s). Push sent: ' +
              Number(result.push_sent_count || 0) + '; registered devices: ' +
              Number(result.push_registered_device_count || 0) + '; students without a registered device: ' +
              Number(result.push_missing_device_count || 0) + '; push failed: ' +
              Number(result.push_failed_count || 0) + '.'
          );
      } catch (error) { notice('Could not send notice: ' + error.message); }
      return;
  }

  if (form.id === 'guardForm') {
      const fullName = data.full_name.trim();
      const guardCode = data.staff_code.trim();
      const password = data.password;

      if (!fullName || !guardCode || !password) {
          notice('Please complete all guard account fields.');
          return;
      }

      if (password.length < 8) {
          notice('Password must contain at least 8 characters.');
          return;
      }

      try {
          const result = await window.smartMessApi.request(
              '/staff',
              {
                  method: 'POST',
                  body: {
                      full_name: fullName,
                      staff_code: guardCode,
                      password: password
                  }
              }
          );

          await loadManagerData();
          render();

          notice(
              `Security Guard account created successfully! Guard ID: ${result.staff_code}`
          );

      } catch (error) {
          notice(
              'Could not create guard account: ' + error.message
          );
      }

      return;
  }

  // MANAGER LOGIN
  if (form.id === 'loginForm') {
    let result;

    // Keep authentication errors separate from later dashboard data errors.
    try {
      result = await window.smartMessApi.request(
        '/auth/login',
        {
          method: 'POST',
          body: {
            identity: data.identity.trim(),
            password: data.password
          }
        }
      );
    } catch (error) {
      notice('Login failed: ' + error.message);
      return;
    }

    // Authentication succeeded. Save the session before loading dashboard data.
    window.smartMessApi.setToken(result.token);
    localStorage.setItem(
      'smartmess_user',
      JSON.stringify(result.user)
    );
    state.manager = result.user.full_name;

    try {
      const hasMess = await loadManagerMess();

      state.page = hasMess ? 'Dashboard' : 'Manage mess';
      localStorage.setItem('smartmess_manager_page', state.page);
      render();
    } catch (error) {
      console.error('Login succeeded, but dashboard data could not be loaded:', error);
      renderSessionRestoreError(error);
    }

    return;
  }

  // MANAGER REGISTRATION
  if (form.id === 'signupForm') {
    try {
      const result = await window.smartMessApi.request(
        '/auth/register',
        {
          method: 'POST',
          body: {
            role: 'manager',
            full_name: data.full_name.trim(),
            login_id: data.login_id.trim(),
            email: data.email.trim() || null,
            phone: data.phone.trim() || null,
            password: data.password
          }
        }
      );

      securityFlow.challengeId = result.challenge_id;
      securityFlow.maskedDestination = result.masked_destination || '';
      state.page = 'verify-registration';
      render();
      return;

    } catch (error) {
      notice('Registration failed: ' + error.message);
    }

    return;
  }

  // OTHER FORMS: Keep existing demo functionality for now.

  const d = data;

  if (form.id === 'messForm') {
    const name = String(d.name || '').trim();
    const address = String(d.address || '').trim();
    const latitudeText = String(d.latitude ?? '').trim();
    const longitudeText = String(d.longitude ?? '').trim();

    if ((latitudeText === '') !== (longitudeText === '')) {
      notice('Choose a complete map location, or leave both coordinates empty.');
      return;
    }
    const latitude = latitudeText === '' ? null : Number(latitudeText);
    const longitude = longitudeText === '' ? null : Number(longitudeText);
    if (latitude !== null && (!Number.isFinite(latitude) || latitude < -90 || latitude > 90)) {
      notice('Latitude must be a number between -90 and 90.');
      return;
    }
    if (longitude !== null && (!Number.isFinite(longitude) || longitude < -180 || longitude > 180)) {
      notice('Longitude must be a number between -180 and 180.');
      return;
    }
    const capacity = Number(d.capacity);

    if (!name || name.length > 150) {
      notice('Please enter a valid mess name (maximum 150 characters).');
      return;
    }

    if (address.length > 255) {
      notice('Address must be 255 characters or fewer.');
      return;
    }

    if (!Number.isInteger(capacity) || capacity < 1) {
      notice('Please enter a whole-number capacity of at least 1.');
      return;
    }

    try {
      const result = await window.smartMessApi.request(
        '/messes',
        {
          method: 'POST',
          body: { name, address, capacity, latitude, longitude }
        }
      );

      await loadManagerMess(result.id);
      state.page = 'Manage mess';
      render();
      notice(`Mess created successfully! Your new Mess ID is ${result.mess_code}. Its data is separate from your other messes.`);
    } catch (error) {
      notice('Could not create mess: ' + error.message);
    }

    return;
  }

  if (form.id === 'messSettingsForm') {
    const name = String(d.name || '').trim();
    const address = String(d.address || '').trim();
    const latitudeText = String(d.latitude ?? '').trim();
    const longitudeText = String(d.longitude ?? '').trim();

    if ((latitudeText === '') !== (longitudeText === '')) {
      notice('Enter both latitude and longitude, or clear both fields.');
      return;
    }

    const latitude = latitudeText === '' ? null : Number(latitudeText);
    const longitude = longitudeText === '' ? null : Number(longitudeText);
    if (latitude !== null && (!Number.isFinite(latitude) || latitude < -90 || latitude > 90)) {
      notice('Latitude must be a number between -90 and 90.');
      return;
    }
    if (longitude !== null && (!Number.isFinite(longitude) || longitude < -180 || longitude > 180)) {
      notice('Longitude must be a number between -180 and 180.');
      return;
    }

    const capacity = Number(d.capacity);

    if (!name || name.length > 150) {
      notice('Please enter a valid mess name (maximum 150 characters).');
      return;
    }

    if (address.length > 255) {
      notice('Address must be 255 characters or fewer.');
      return;
    }

    if (!Number.isInteger(capacity) || capacity < 1) {
      notice('Capacity must be a whole number greater than zero.');
      return;
    }

    if (capacity < Number(state.activeMembers || 0)) {
      notice(`Capacity cannot be lower than your ${state.activeMembers} active members.`);
      return;
    }

    try {
      await window.smartMessApi.request(
        '/my-mess',
        {
          method: 'PUT',
          body: { name, address, capacity, latitude, longitude }
        }
      );

      await loadManagerMess();
      state.page = 'Manage mess';
      render();
      notice('Mess details updated successfully.');
    } catch (error) {
      notice('Could not update mess details: ' + error.message);
    }

    return;
  }

  
  if (form.id === 'floorForm') {
      const name = String(data.name || '').trim();
      if (!name || name.length > 60) {
          notice('Floor name must contain 1 to 60 characters.');
          return;
      }
      try {
          await window.smartMessApi.request('/floors', {
              method: 'POST',
              body: { name }
          });
          await loadManagerData();
          render();
          notice('Floor created successfully.');
      } catch (error) {
          notice('Could not create floor: ' + error.message);
      }
      return;
  }

  if (form.id === 'blockForm') {
      const floorId = Number(data.floor_id);
      const name = String(data.name || '').trim();
      if (!Number.isInteger(floorId) || floorId <= 0 || !name || name.length > 60) {
          notice('Select a floor and enter a valid block name.');
          return;
      }
      try {
          await window.smartMessApi.request('/blocks', {
              method: 'POST',
              body: { floor_id: floorId, name }
          });
          await loadManagerData();
          render();
          notice('Block created successfully under the selected floor.');
      } catch (error) {
          notice('Could not create block: ' + error.message);
      }
      return;
  }

  if (form.id === 'locationForm') {
      const membershipId = Number(data.membership_id);
      const blockId = data.block_id ? Number(data.block_id) : null;
      const floorId = data.floor_id ? Number(data.floor_id) : null;
      if (!Number.isInteger(membershipId) || membershipId <= 0) {
          notice('Please select a valid student.');
          return;
      }
      if (blockId && !floorId) {
          notice('Select a floor before selecting a block.');
          return;
      }
      try {
          await window.smartMessApi.request(`/members/${membershipId}/location`, {
              method: 'POST',
              body: { block_id: blockId, floor_id: floorId }
          });
          await loadManagerData();
          state.selectedMemberId = membershipId;
          locationEditMemberId = null;
          render();
          notice('Student block / floor assignment updated successfully.');
      } catch (error) {
          notice('Could not update student location: ' + error.message);
      }
      return;
  }

  if (form.id === 'expenseForm') {
      const amount = Number(data.amount);
      const scopeType = String(data.scope_type || 'mess');
      if (!Number.isFinite(amount) || amount <= 0) {
          notice('Please enter a valid expense amount.');
          return;
      }
      if (!['mess', 'block', 'floor'].includes(scopeType)) {
          notice('Please select a valid bill sharing area.');
          return;
      }
      if (scopeType !== 'mess' && !data.floor_id) {
          notice('Please select a floor for this bill.');
          return;
      }
      if (scopeType === 'block' && !data.block_id) {
          notice('Please select a block for this bill.');
          return;
      }

      try {
          const result = await window.smartMessApi.request('/expenses', {
              method: 'POST',
              body: {
                  expense_type: data.type,
                  amount,
                  bill_month: data.month,
                  scope_type: scopeType,
                  block_id: data.block_id || null,
                  floor_id: data.floor_id || null
              }
          });

          await loadManagerData();
          render();
          notice(
              `Expense added successfully! ${result.member_count} students charged in ${result.scope_label || 'the selected area'}. Average share: ${money(result.average_share)}.`
          );
      } catch (error) {
          notice('Could not add expense: ' + error.message);
      }
      return;
  }

  if (form.id === 'menuForm') {
    try {
      await window.smartMessApi.request(
        '/menus',
        {
          method: 'POST',
          body: {
            menu_date: d.menu_date,
            breakfast: d.breakfast.trim(),
            lunch: d.lunch.trim(),
            dinner: d.dinner.trim()
          }
        }
      );

      menuDate = d.menu_date;

      await loadManagerData();

      render();

      notice('Daily menu saved successfully!');

    } catch (error) {
      notice('Could not save menu: ' + error.message);
    }

    return;
  }

  if (form.id === 'weeklyMenuForm') {
    const weekday = Number(d.weekday);
    if (!Number.isInteger(weekday) || weekday < 0 || weekday > 6) {
      notice('Please select a valid weekday.');
      return;
    }

    try {
      await window.smartMessApi.request('/menu-templates', {
        method: 'POST',
        body: {
          weekday,
          breakfast: String(d.breakfast || '').trim(),
          lunch: String(d.lunch || '').trim(),
          dinner: String(d.dinner || '').trim()
        }
      });

      selectedTemplateDay = weekday;
      await loadManagerData();
      render();
      notice(`${WEEKDAY_LABELS[weekday]} weekly menu saved successfully.`);
    } catch (error) {
      notice('Could not save weekly menu: ' + error.message);
    }

    return;
  }

  if (form.id === 'mealPricesForm') {
    const prices = {
      breakfast: Number(data.breakfast),
      lunch: Number(data.lunch),
      dinner: Number(data.dinner)
    };
    if (Object.values(prices).some(price => !Number.isFinite(price) || price < 0 || price > 1000000)) {
      notice('Please enter valid meal prices between ৳0 and ৳1,000,000.');
      return;
    }

    try {
      await window.smartMessApi.request('/meal-prices', {
        method: 'PUT',
        body: prices
      });
      await loadManagerData();
      render();
      notice('Meal prices saved successfully.');
    } catch (error) {
      notice('Could not save meal prices: ' + error.message);
    }
    return;
  }

  if (form.id === 'mealTopupForm') {
    const membershipId = Number(data.membership_id);
    const amount = Number(data.amount);
    if (!Number.isInteger(membershipId) || membershipId <= 0 ||
        !Number.isFinite(amount) || amount < 0.01 || amount > 1000000) {
      notice('Please select a student and enter a valid top-up amount.');
      return;
    }

    try {
      await window.smartMessApi.request(`/meal-wallets/${membershipId}/top-up`, {
        method: 'POST',
        body: {
          amount,
          note: String(data.note || '').trim()
        }
      });
      await loadManagerData();
      render();
      notice('Student meal wallet topped up successfully.');
    } catch (error) {
      notice('Could not add wallet balance: ' + error.message);
    }
    return;
  }


  if (form.id === 'roomForm') {
      const membershipId = Number(data.membership_id);
      const roomLabel = String(data.room_label || '').trim();

      if (!Number.isInteger(membershipId) || membershipId <= 0) {
          notice('Please select a valid student.');
          return;
      }

      if (roomLabel.length > 30) {
          notice('Room number must be 30 characters or fewer.');
          return;
      }

      try {
          await window.smartMessApi.request(
              `/members/${membershipId}/room`,
              {
                  method: 'POST',
                  body: { room_label: roomLabel }
              }
          );

          await loadManagerData();
          state.selectedMemberId = membershipId;
          render();
          notice(roomLabel
              ? 'Room number saved successfully.'
              : 'Room number cleared successfully.');
      } catch (error) {
          notice('Could not update room number: ' + error.message);
      }

      return;
  }

  if (form.id === 'dutyForm') {
      const dutyDate = data.duty_date;
      const dutyName = data.duty_name.trim();
      const membershipId = Number(data.membership_id);
      const scopeType = String(data.scope_type || 'mess');

      if (!dutyDate || !dutyName || !membershipId) {
          notice('Please complete all cleaning duty fields.');
          return;
      }

      if (!['mess', 'block', 'floor'].includes(scopeType)) {
          notice('Please select a valid cleaning area.');
          return;
      }
      if (scopeType !== 'mess' && !data.floor_id) {
          notice('Please select a floor for this cleaning duty.');
          return;
      }
      if (scopeType === 'block' && !data.block_id) {
          notice('Please select a block for this cleaning duty.');
          return;
      }

      try {
          await window.smartMessApi.request(
              '/cleaning-duties',
              {
                  method: 'POST',
                  body: {
                      duty_date: dutyDate,
                      duty_name: dutyName,
                      membership_id: membershipId,
                      scope_type: scopeType,
                      block_id: data.block_id || null,
                      floor_id: data.floor_id || null
                  }
              }
          );

          await loadManagerData();
          render();

          notice(
              'Cleaning duty assigned successfully! The student has been notified.'
          );

      } catch (error) {
          notice(
              'Could not assign cleaning duty: ' + error.message
          );
      }

      return;
  }



  if (form.id === 'correctionForm') {
      const recordId = Number(data.record_id);
      const eventType = data.event_type;
      const reason = data.reason.trim();

      if (!Number.isInteger(recordId) || recordId <= 0) {
          notice('Please select a valid gate record.');
          return;
      }

      if (!['ENTRY', 'EXIT'].includes(eventType)) {
          notice('Please select a valid event type.');
          return;
      }

      if (reason.length < 5) {
          notice('Please provide a correction reason of at least 5 characters.');
          return;
      }

      try {
          await window.smartMessApi.request(
              `/gate-events/${recordId}/correct`,
              {
                  method: 'POST',
                  body: {
                      event_type: eventType,
                      reason: reason
                  }
              }
          );

          await loadManagerData();

          render();

          notice(
              'Gate record corrected successfully. Audit history updated.'
          );

      } catch (error) {
          notice(
              'Could not correct gate record: ' + error.message
          );
      }

      return;
  }

    if (form.id === 'replyForm') {
        const issueId = Number(data.issue_id);
        const reply = String(data.reply || '').trim();

        if (!issueId) {
            notice('Please select a student report first.');
            return;
        }

        if (!reply) {
            notice('Please write a reply first.');
            return;
        }

        try {
            await window.smartMessApi.request(
                `/issues/${issueId}/reply`,
                {
                    method: 'POST',
                    body: {
                        reply: reply
                    }
                }
            );

            await loadManagerData();

            render();

            notice('Your reply was successfully sent to the student.');

        } catch (error) {
            notice('Could not send reply: ' + error.message);
        }

        return;
    }
});

app.addEventListener('change', function(event) {
    const target = event.target;
    if (!target) return;

    if (target.id === 'activeMessSelector') {
        switchManagerMess(target.value);
        return;
    }

    if (target.id === 'expenseScopeType') {
        expenseScopeType = target.value;
        if (expenseScopeType === 'mess') {
            expenseBlockId = '';
            expenseFloorId = '';
        }
        render();
        return;
    }
    if (target.id === 'expenseFloorId') {
        expenseFloorId = target.value;
        expenseBlockId = '';
        render();
        return;
    }
    if (target.id === 'expenseBlockId') {
        expenseBlockId = target.value;
        return;
    }
    if (target.id === 'dutyScopeType') {
        cleaningScopeType = target.value;
        if (cleaningScopeType === 'mess') {
            cleaningBlockId = '';
            cleaningFloorId = '';
        }
        render();
        return;
    }
    if (target.id === 'dutyFloorId') {
        cleaningFloorId = target.value;
        cleaningBlockId = '';
        render();
        return;
    }
    if (target.id === 'dutyBlockId') {
        cleaningBlockId = target.value;

        // Refresh only the student selector so the entered date and task stay intact.
        const blockMembers = state.members.filter(member =>
            member[4] === 'Active' &&
            Number(member[10]) === Number(cleaningBlockId) &&
            Number(member[12]) === Number(cleaningFloorId)
        );
        const memberSelect = app.querySelector('#dutyMembershipId');
        if (memberSelect) {
            const placeholder = document.createElement('option');
            placeholder.value = '';
            placeholder.textContent = 'Select a student';
            const options = blockMembers.map(member => {
                const option = document.createElement('option');
                option.value = String(Number(member[5]));
                option.textContent = String(member[0]) + ' · ' + String(member[1]);
                return option;
            });
            memberSelect.replaceChildren(placeholder, ...options);
            memberSelect.disabled = blockMembers.length === 0;
        }

        const submitButton = app.querySelector('#dutyForm button[type="submit"]');
        if (submitButton) submitButton.disabled = blockMembers.length === 0;

        let emptyMessage = app.querySelector('#dutyNoMembers');
        if (blockMembers.length === 0 && !emptyMessage) {
            emptyMessage = document.createElement('p');
            emptyMessage.id = 'dutyNoMembers';
            emptyMessage.className = 'subtle';
            emptyMessage.textContent = 'No active students are assigned to the selected area. Assign students from the Members page first.';
            app.querySelector('#dutyForm')?.after(emptyMessage);
        } else if (blockMembers.length > 0 && emptyMessage) {
            emptyMessage.remove();
        }
        return;
    }
    if (target.id === 'memberLocationFloor') {
        locationEditFloorId = target.value;
        locationEditBlockId = '';
        render();
        return;
    }
    if (target.id === 'memberLocationBlock') {
        locationEditBlockId = target.value;
        return;
    }

    if (target.id === 'weeklyTemplateDay') {
        selectedTemplateDay = Number(event.target.value);
        render();
    }

    if (event.target && event.target.id === 'menuDate') {
        menuDate = event.target.value || getLocalDateString();
        render();
    }

    if (event.target && event.target.id === 'reportMonth') {
        reportMonth = event.target.value || getBangladeshMonthString();
        render();
    }
});

restoreManagerSession();
