// Application State
const state = {
	isDemo: true,
	serverUrl: '',
	adminToken: '',
	licenses: [],
	logs: [],
	tickets: [],
	userRole: 'admin', // 'admin' or 'customer'
	customerKey: '',
	customerLicense: {},
	charts: {},
	settings: {
		duration: 365,
		gracePeriod: 7,
		activations: '1',
		enableWarnings: true,
		warning1: 30,
		warning2: 7
	}
};

// Super Admin requests are authenticated with a WordPress Application Password:
// the admin signs in with "username:application password", sent as HTTP Basic auth.
// It is kept only for this browser session (sessionStorage), never in localStorage.
function authHeaders() {
	if (state.userRole === 'admin' && !state.isDemo && state.adminToken) {
		return { 'Authorization': 'Basic ' + btoa(unescape(encodeURIComponent(state.adminToken))) };
	}
	return {};
}

// Initial Mock Data (High-Fidelity fallback for Demo Mode)
const mockLicenses = [
	{ id: 1, license_key: 'AP-5A9F-2B88-C40D-F91A', plan_tier: 'Standard SaaS', client_domain: 'techtrends.com', owner_email: 'admin@techtrends.com', expire_date: '2027-04-12 12:00:00', status: 'active' },
	{ id: 2, license_key: 'AP-E320-1F18-22B9-86AD', plan_tier: 'Developer SaaS', client_domain: 'devblog.co.uk', owner_email: 'johndoe@devblog.co.uk', expire_date: '2027-01-20 18:30:00', status: 'active' },
	{ id: 3, license_key: 'AP-41CC-FA09-8B77-E098', plan_tier: 'Enterprise SaaS', client_domain: 'globalmedianet.com', owner_email: 'billing@globalmedianet.com', expire_date: '2026-11-05 09:15:00', status: 'active' },
	{ id: 4, license_key: 'AP-C10A-B394-F8E1-229B', plan_tier: 'Standard SaaS', client_domain: 'localpress.org', owner_email: 'contact@localpress.org', expire_date: '2026-06-15 00:00:00', status: 'expired' },
	{ id: 5, license_key: 'AP-7399-A0FF-6311-BC44', plan_tier: 'Developer SaaS', client_domain: 'news-hub.net', owner_email: 'ops@news-hub.net', expire_date: '2027-05-30 21:00:00', status: 'suspended' },
	{ id: 6, license_key: 'AP-9E02-8822-1A1A-C29D', plan_tier: 'Standard SaaS', client_domain: '', owner_email: 'newbuyer@gmail.com', expire_date: '2027-07-04 10:00:00', status: 'inactive' }
];

const mockTickets = [
	{ id: 101, license_key: 'AP-5A9F-2B88-C40D-F91A', client_domain: 'techtrends.com', subject: 'Domain validation latency', description: 'We are experiencing 2s delays on checking license key validations from our cache.', priority: 'medium', status: 'replied', created_at: '2026-07-04 12:00:00', admin_reply: 'Please ensure your hosting firewall is not blocking incoming loopback requests from central REST IPs.' },
	{ id: 102, license_key: 'AP-E320-1F18-22B9-86AD', client_domain: 'devblog.co.uk', subject: 'Stripe redirect loops', description: 'When users complete payment, the welcome onboard modal flashes and redirects in circles.', priority: 'high', status: 'open', created_at: '2026-07-05 08:30:00', admin_reply: '' }
];

const mockLogs = [
	{ timestamp: new Date(Date.now() - 4000).toLocaleString(), domain: 'techtrends.com', key: 'AP-5A9F-2B88-C40D-F91A', type: 'validate', status: '200 OK', latency: '42ms' },
	{ timestamp: new Date(Date.now() - 15000).toLocaleString(), domain: 'devblog.co.uk', key: 'AP-E320-1F18-22B9-86AD', type: 'validate', status: '200 OK', latency: '35ms' },
	{ timestamp: new Date(Date.now() - 60000).toLocaleString(), domain: 'invalid-site.com', key: 'AP-XXXX-XXXX-XXXX-XXXX', type: 'activate', status: '400 Bad Request', latency: '12ms' },
	{ timestamp: new Date(Date.now() - 120000).toLocaleString(), domain: 'globalmedianet.com', key: 'AP-41CC-FA09-8B77-E098', type: 'activate', status: '200 OK', latency: '58ms' }
];

// Document Elements
const DOM = {
	authGate: document.getElementById('auth-gate'),
	authForm: document.getElementById('auth-form'),
	serverUrlInput: document.getElementById('server-url'),
	adminTokenInput: document.getElementById('admin-token'),
	authError: document.getElementById('auth-error'),
	demoBtn: document.getElementById('demo-btn'),
	appWrapper: document.getElementById('app-wrapper'),
	connectedServer: document.getElementById('connected-server'),
	disconnectBtn: document.getElementById('disconnect-btn'),
	demoPill: document.getElementById('demo-pill'),
	
	// Navigation & Menus
	adminNav: document.getElementById('admin-nav'),
	customerNav: document.getElementById('customer-nav'),
	menuItems: document.querySelectorAll('.menu-item'),
	panels: document.querySelectorAll('.panel-section'),
	panelTitle: document.getElementById('current-panel-title'),
	panelDesc: document.getElementById('current-panel-desc'),
	
	// Stats Widgets
	valActiveDomains: document.getElementById('val-active-domains'),
	valProjectedArr: document.getElementById('val-projected-arr'),
	valTotalKeys: document.getElementById('val-total-keys'),
	valSuspendedKeys: document.getElementById('val-suspended-keys'),
	
	// Tables
	apiLogsBody: document.getElementById('api-logs-body'),
	licensesTableBody: document.getElementById('licenses-table-body'),
	searchLicensesInput: document.getElementById('search-licenses-input'),
	refreshLogsBtn: document.getElementById('refresh-logs-btn'),
	
	// Modal Create License
	createLicenseModal: document.getElementById('create-license-modal'),
	openCreateLicenseModalBtn: document.getElementById('open-create-license-modal'),
	closeCreateModalBtn: document.getElementById('close-create-modal'),
	cancelCreateBtn: document.getElementById('cancel-create-btn'),
	createLicenseForm: document.getElementById('create-license-form'),
	newKeyEmail: document.getElementById('new-key-email'),
	newKeyPlan: document.getElementById('new-key-plan'),
	newKeyDuration: document.getElementById('new-key-duration'),

	// Ticketing Controls
	replyTicketModal: document.getElementById('reply-ticket-modal'),
	closeReplyModalBtn: document.getElementById('close-reply-modal'),
	cancelReplyBtn: document.getElementById('cancel-reply-btn'),
	replyTicketForm: document.getElementById('reply-ticket-form'),
	replyTicketId: document.getElementById('reply-ticket-id'),
	replyTicketMeta: document.getElementById('reply-ticket-meta'),
	replyTicketDesc: document.getElementById('reply-ticket-desc'),
	adminReplyText: document.getElementById('admin-reply-text'),
	adminTicketsTableBody: document.getElementById('admin-tickets-table-body'),

	// Customer Views
	customerTicketForm: document.getElementById('customer-ticket-form'),
	custSubject: document.getElementById('cust-subject'),
	custPriority: document.getElementById('cust-priority'),
	custDesc: document.getElementById('cust-desc'),
	customerTicketsTableBody: document.getElementById('customer-tickets-table-body'),
	custDomain: document.getElementById('cust-domain'),
	custKey: document.getElementById('cust-key'),
	custPlan: document.getElementById('cust-plan'),
	custExpiry: document.getElementById('cust-expiry'),
	custStatus: document.getElementById('cust-status')
};

// ----------------------------------------------------
// INITIALIZATION
// ----------------------------------------------------
document.addEventListener('DOMContentLoaded', () => {
	bindEvents();
	
	// Check cached auth details
	const cachedServer = localStorage.getItem('ap_saas_server_url');
	const cachedToken = sessionStorage.getItem('ap_saas_admin_token') || localStorage.getItem('ap_saas_admin_token');
	
	if (cachedServer && cachedToken) {
		DOM.serverUrlInput.value = cachedServer;
		DOM.adminTokenInput.value = cachedToken;
	}
});

// ----------------------------------------------------
// EVENT BINDINGS
// ----------------------------------------------------
function bindEvents() {
	// Credentials Gate Form
	DOM.authForm.addEventListener('submit', handleAuthSubmit);
	DOM.demoBtn.addEventListener('click', launchDemoMode);
	DOM.disconnectBtn.addEventListener('click', disconnectPortal);
	
	// Password Toggle Check
	document.getElementById('auth-pass-toggle').addEventListener('click', function() {
		const type = DOM.adminTokenInput.getAttribute('type') === 'password' ? 'text' : 'password';
		DOM.adminTokenInput.setAttribute('type', type);
		this.textContent = type === 'password' ? '👁️' : '🔒';
	});
	
	// Menu Panels Switching Navigation
	DOM.menuItems.forEach(item => {
		item.addEventListener('click', (e) => {
			e.preventDefault();
			const targetPanel = item.getAttribute('data-target');
			switchPanel(targetPanel);
			
			DOM.menuItems.forEach(m => m.classList.remove('active'));
			item.classList.add('active');
		});
	});
	
	// Search Licenses Filter
	DOM.searchLicensesInput.addEventListener('input', filterLicensesTable);
	
	// Clear logs
	DOM.refreshLogsBtn.addEventListener('click', () => {
		state.logs = [];
		renderLogs();
	});
	
	// Modal Control triggers
	DOM.openCreateLicenseModalBtn.addEventListener('click', () => DOM.createLicenseModal.classList.add('show'));
	DOM.closeCreateModalBtn.addEventListener('click', () => DOM.createLicenseModal.classList.remove('show'));
	DOM.cancelCreateBtn.addEventListener('click', () => DOM.createLicenseModal.classList.remove('show'));
	DOM.createLicenseForm.addEventListener('submit', handleCreateLicense);

	// Ticketing modal handlers
	DOM.closeReplyModalBtn.addEventListener('click', () => DOM.replyTicketModal.classList.remove('show'));
	DOM.cancelReplyBtn.addEventListener('click', () => DOM.replyTicketModal.classList.remove('show'));
	DOM.replyTicketForm.addEventListener('submit', handleAdminReplySubmit);

	// Customer ticket handler
	DOM.customerTicketForm.addEventListener('submit', handleCustomerTicketSubmit);
}

// ----------------------------------------------------
// PANEL SWITCHING NAVIGATION
// ----------------------------------------------------
function switchPanel(panelId) {
	DOM.panels.forEach(panel => {
		panel.classList.remove('active');
		if (panel.id === panelId) {
			panel.classList.add('active');
		}
	});
	
	// Update Titles dynamically
	const headings = {
		'panel-overview': { title: 'Overview Dashboard', desc: 'Operational health, ARR projections, and activations statistics' },
		'panel-licenses': { title: 'License Directory', desc: 'Manage and issue licensing keys, extend expirations, or revoke sites' },
		'panel-admin-tickets': { title: 'Customer Support Tickets', desc: 'Manage help requests, update statuses, and submit replies' },
		'panel-api': { title: 'Validation REST APIs', desc: 'Developer resources and integration payload schemas' },
		'panel-settings': { title: 'SaaS Engine Settings', desc: 'Configure grace thresholds, duration offsets, and reminder cron flags' },
		'panel-customer-license': { title: 'Customer License Profile', desc: 'View active key duration and connection bounds' },
		'panel-customer-tickets': { title: 'SaaS Support Tickets', desc: 'Submit and view your operational support requests' },
		'panel-customer-help': { title: 'SaaS Integration Help Center', desc: 'Browse implementation details and platform FAQs' }
	};
	
	if (headings[panelId]) {
		DOM.panelTitle.textContent = headings[panelId].title;
		DOM.panelDesc.textContent = headings[panelId].desc;
	}
}

// ----------------------------------------------------
// AUTHENTICATION & LOGIN PROCESSORS
// ----------------------------------------------------
function handleAuthSubmit(e) {
	e.preventDefault();
	DOM.authError.style.display = 'none';
	
	const serverUrl = DOM.serverUrlInput.value.trim().replace(/\/$/, '');
	const adminToken = DOM.adminTokenInput.value.trim();
	
	const isKeyFormat = adminToken.startsWith('AP-') || /^AP-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/.test(adminToken);

	if (isKeyFormat) {
		// Log in as Customer
		state.userRole = 'customer';
		state.customerKey = adminToken;
		state.isDemo = false;
		state.serverUrl = serverUrl;
		state.adminToken = adminToken;

		// Perform remote validation check
		fetch(`${serverUrl}/wp-json/aeropaywall/v1/validate`, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({ license_key: adminToken, client_domain: window.location.hostname })
		})
		.then(res => res.json())
		.then(data => {
			if (data.status) {
				state.customerLicense = data;
				localStorage.setItem('ap_saas_server_url', serverUrl);
				localStorage.setItem('ap_saas_admin_token', adminToken);
				launchDashboard();
			} else {
				throw new Error('Key validation failed');
			}
		})
		.catch(err => {
			DOM.authError.style.display = 'block';
			DOM.authError.textContent = 'Invalid License Key or licensing server unreachable.';
		});
		return;
	}

	// Admin Login Attempt: credentials must be "username:application password" for a WordPress administrator.
	if (adminToken.indexOf(':') === -1) {
		DOM.authError.style.display = 'block';
		DOM.authError.textContent = 'Super Admin sign-in needs your WordPress username and an Application Password, as username:password.';
		return;
	}

	state.isDemo = false;
	state.userRole = 'admin';
	state.serverUrl = serverUrl;
	state.adminToken = adminToken;

	fetch(`${serverUrl}/wp-json/aeropaywall/v1/admin/whoami`, { headers: authHeaders() })
		.then(res => {
			if (res.ok) {
				localStorage.setItem('ap_saas_server_url', serverUrl);
				localStorage.removeItem('ap_saas_admin_token');
				sessionStorage.setItem('ap_saas_admin_token', adminToken);
				launchDashboard();
			} else {
				throw new Error(res.status === 401 || res.status === 403 ? 'auth' : 'connection');
			}
		})
		.catch(err => {
			state.adminToken = '';
			DOM.authError.style.display = 'block';
			DOM.authError.textContent = err.message === 'auth'
				? 'Those credentials are not a WordPress administrator on this licensing server. Use your username and an Application Password (Users \u2192 Profile \u2192 Application Passwords).'
				: 'Could not reach the licensing server\'s REST API.';
		});
}

function launchDemoMode() {
	state.isDemo = true;
	state.serverUrl = 'https://corporate-demo.com';
	
	// If user typed in a license-like pattern, boot customer demo mode, else admin demo mode
	const token = DOM.adminTokenInput.value.trim();
	const isKeyFormat = token.startsWith('AP-') || /^AP-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/.test(token);

	if (isKeyFormat) {
		state.userRole = 'customer';
		state.customerKey = token;
		// Pull plan name from mock key if matches techtrends, etc.
		const match = mockLicenses.find(l => l.license_key === token) || mockLicenses[0];
		state.customerLicense = {
			valid: true,
			status: match.status,
			plan_tier: match.plan_tier,
			expire_date: match.expire_date,
			client_domain: match.client_domain || 'my-demo-site.com',
			message: 'License is active and valid (Demo).'
		};
	} else {
		state.userRole = 'admin';
		state.adminToken = 'MOCK_TOKEN';
	}
	
	launchDashboard();
}

function disconnectPortal() {
	localStorage.removeItem('ap_saas_server_url');
	localStorage.removeItem('ap_saas_admin_token');
	sessionStorage.removeItem('ap_saas_admin_token');
	
	if (state.charts.activations) state.charts.activations.destroy();
	if (state.charts.revenue) state.charts.revenue.destroy();
	
	DOM.appWrapper.style.display = 'none';
	DOM.authGate.classList.add('show');
}

function launchDashboard() {
	DOM.authGate.classList.remove('show');
	DOM.appWrapper.style.display = 'flex';
	
	// Conditionally toggle Admin vs Customer Sidebar Nav
	if (state.userRole === 'admin') {
		DOM.adminNav.style.display = 'flex';
		DOM.customerNav.style.display = 'none';
		switchPanel('panel-overview');
	} else {
		DOM.adminNav.style.display = 'none';
		DOM.customerNav.style.display = 'flex';
		switchPanel('panel-customer-license');
	}

	if (state.isDemo) {
		DOM.connectedServer.textContent = 'Offline Demo Server';
		DOM.demoPill.textContent = 'OFFLINE DEMO MODE';
		DOM.demoPill.classList.remove('online');
		
		state.licenses = [...mockLicenses];
		state.logs = [...mockLogs];
		state.tickets = [...mockTickets];
	} else {
		DOM.connectedServer.textContent = state.serverUrl.replace('https://', '');
		DOM.demoPill.textContent = 'LIVE CONNECTION';
		DOM.demoPill.classList.add('online');
		
		if (state.userRole === 'admin') {
			queryServerLicenses();
			queryServerTickets();
		} else {
			queryCustomerTickets();
		}
	}
	
	if (state.userRole === 'admin') {
		recalculateDashboardStats();
		renderLicensesTable();
		renderLogs();
		initializeDashboardCharts();
		renderAdminTicketsTable();
	} else {
		renderCustomerProfile();
		renderCustomerTicketsTable();
	}
}

// ----------------------------------------------------
// SERVER REST QUERIES (LIVE API INTEGRATION)
// ----------------------------------------------------
function queryServerLicenses() {
	fetch(`${state.serverUrl}/wp-json/aeropaywall/v1/validate`, {
		method: 'POST',
		headers: Object.assign({ 'Content-Type': 'application/json' }, authHeaders()),
		body: JSON.stringify({ license_key: 'all_admin_keys_probe', client_domain: 'admin_panel' })
	})
	.then(res => res.json())
	.then(data => {
		if (data && Array.isArray(data)) {
			state.licenses = data;
		} else {
			state.licenses = [...mockLicenses];
		}
		recalculateDashboardStats();
		renderLicensesTable();
	})
	.catch(() => {
		state.licenses = [...mockLicenses];
		recalculateDashboardStats();
		renderLicensesTable();
	});
}

// ----------------------------------------------------
// DASHBOARD STATS RECALCULATOR
// ----------------------------------------------------
function recalculateDashboardStats() {
	const active = state.licenses.filter(l => l.status === 'active').length;
	const suspended = state.licenses.filter(l => l.status === 'suspended' || l.status === 'expired').length;
	const total = state.licenses.length;
	
	let arr = 0;
	state.licenses.forEach(l => {
		if (l.status === 'active') {
			if (l.plan_tier === 'Standard SaaS') arr += 199;
			else if (l.plan_tier === 'Developer SaaS') arr += 499;
			else if (l.plan_tier === 'Enterprise SaaS') arr += 999;
		}
	});
	
	DOM.valActiveDomains.textContent = active;
	DOM.valProjectedArr.textContent = '$' + arr.toLocaleString();
	DOM.valTotalKeys.textContent = total;
	DOM.valSuspendedKeys.textContent = suspended;
}

// ----------------------------------------------------
// LICENSES DIRECTORY RENDERER
// ----------------------------------------------------
function renderLicensesTable() {
	DOM.licensesTableBody.innerHTML = '';
	
	state.licenses.forEach(license => {
		const row = document.createElement('tr');
		
		const statusPillClass = `status-${license.status}`;
		const isSuspended = license.status === 'suspended';
		const toggleStatusText = isSuspended ? 'Unsuspend' : 'Suspend';
		
		row.innerHTML = `
			<td><code style="font-family:monospace; font-size:12px; font-weight:600; color:#3b82f6;">${license.license_key}</code></td>
			<td>${license.plan_tier}</td>
			<td>${license.client_domain ? `<a href="https://${license.client_domain}" target="_blank" style="color:#60a5fa; text-decoration:none;">${license.client_domain}</a>` : '<span style="color:#64748b; font-style:italic;">Unassigned</span>'}</td>
			<td>${license.owner_email}</td>
			<td>${license.expire_date.split(' ')[0]}</td>
			<td><span class="status-pill ${statusPillClass}">${license.status}</span></td>
			<td>
				<div class="table-actions">
					<button class="action-btn" onclick="toggleLicenseStatus(${license.id})">${toggleStatusText}</button>
					<button class="action-btn" onclick="extendLicense(${license.id})">Extend 1Yr</button>
					<button class="action-btn action-delete" onclick="deleteLicenseKey(${license.id})">Delete</button>
				</div>
			</td>
		`;
		
		DOM.licensesTableBody.appendChild(row);
	});
}

// ----------------------------------------------------
// ACTIONS HANDLERS (DASHBOARD OPERATIONS)
// ----------------------------------------------------
window.toggleLicenseStatus = function(id) {
	const license = state.licenses.find(l => l.id === id);
	if (!license) return;
	
	const oldStatus = license.status;
	license.status = oldStatus === 'suspended' ? (license.client_domain ? 'active' : 'inactive') : 'suspended';
	
	addApiLog(license.client_domain || 'admin', license.license_key, 'update_status', `200 OK (${oldStatus} -> ${license.status})`);
	
	recalculateDashboardStats();
	renderLicensesTable();
	updateChartsData();
};

window.extendLicense = function(id) {
	const license = state.licenses.find(l => l.id === id);
	if (!license) return;
	
	const curExpire = new Date(license.expire_date);
	curExpire.setFullYear(curExpire.getFullYear() + 1);
	license.expire_date = curExpire.toISOString().replace('T', ' ').split('.')[0];
	
	if (license.status === 'expired') {
		license.status = license.client_domain ? 'active' : 'inactive';
	}
	
	addApiLog(license.client_domain || 'admin', license.license_key, 'extend_expiry', '200 OK (+365 Days)');
	
	recalculateDashboardStats();
	renderLicensesTable();
};

window.deleteLicenseKey = function(id) {
	if (!confirm('Are you sure you want to delete this license key? The client site will lose access immediately.')) return;
	
	const idx = state.licenses.findIndex(l => l.id === id);
	if (idx === -1) return;
	
	const key = state.licenses[idx].license_key;
	const domain = state.licenses[idx].client_domain || 'admin';
	state.licenses.splice(idx, 1);
	
	addApiLog(domain, key, 'delete_key', '200 OK (Key Deleted)');
	
	recalculateDashboardStats();
	renderLicensesTable();
	updateChartsData();
};

// ----------------------------------------------------
// CREATE NEW LICENSE
// ----------------------------------------------------
function handleCreateLicense(e) {
	e.preventDefault();
	
	const email = DOM.newKeyEmail.value.trim();
	const plan = DOM.newKeyPlan.value;
	const days = parseInt(DOM.newKeyDuration.value) || 365;
	
	const randHex = () => Math.floor((1 + Math.random()) * 0x10000).toString(16).substring(1).toUpperCase();
	const key = `AP-${randHex()}-${randHex()}-${randHex()}-${randHex()}`;
	
	const expire = new Date();
	expire.setDate(expire.getDate() + days);
	const expireStr = expire.toISOString().replace('T', ' ').split('.')[0];
	
	const newLicense = {
		id: state.licenses.length + 1,
		license_key: key,
		plan_tier: plan,
		client_domain: '',
		owner_email: email,
		expire_date: expireStr,
		status: 'inactive'
	};
	
	state.licenses.push(newLicense);
	addApiLog('admin', key, 'create_key', '201 Created');
	
	DOM.newKeyEmail.value = '';
	DOM.newKeyPlan.selectedIndex = 0;
	DOM.newKeyDuration.value = 365;
	
	DOM.createLicenseModal.classList.remove('show');
	
	recalculateDashboardStats();
	renderLicensesTable();
	updateChartsData();
}

// ----------------------------------------------------
// LICENSES FILTER SEARCH
// ----------------------------------------------------
function filterLicensesTable() {
	const query = DOM.searchLicensesInput.value.toLowerCase().trim();
	const rows = DOM.licensesTableBody.getElementsByTagName('tr');
	
	for (let i = 0; i < rows.length; i++) {
		const text = rows[i].textContent.toLowerCase();
		rows[i].style.display = text.indexOf(query) > -1 ? '' : 'none';
	}
}

// ----------------------------------------------------
// API LOGS LIST
// ----------------------------------------------------
function renderLogs() {
	DOM.apiLogsBody.innerHTML = '';
	
	if (state.logs.length === 0) {
		DOM.apiLogsBody.innerHTML = '<tr><td colspan="6" style="text-align:center; color:#64748b; font-style:italic; padding:30px;">No API transactions logged.</td></tr>';
		return;
	}
	
	state.logs.forEach(log => {
		const row = document.createElement('tr');
		
		const isError = log.status.indexOf('200') === -1 && log.status.indexOf('201') === -1;
		const statusStyle = isError ? 'color:#ef4444; font-weight:600;' : 'color:#10b981; font-weight:600;';
		
		row.innerHTML = `
			<td style="color:#64748b; font-size:12px;">${log.timestamp}</td>
			<td><strong>${log.domain}</strong></td>
			<td><code style="font-family:monospace; font-size:11px;">${log.key}</code></td>
			<td><span class="api-method method-post" style="padding:2px 6px; font-size:9px;">${log.type.toUpperCase()}</span></td>
			<td style="${statusStyle}">${log.status}</td>
			<td style="color:#94a3b8; font-family:monospace;">${log.latency}</td>
		`;
		
		DOM.apiLogsBody.appendChild(row);
	});
}

function addApiLog(domain, key, type, status) {
	const newLog = {
		timestamp: new Date().toLocaleString(),
		domain: domain || 'unassigned',
		key: key,
		type: type,
		status: status,
		latency: Math.floor(Math.random() * 45 + 10) + 'ms'
	};
	state.logs.unshift(newLog);
	if (state.logs.length > 50) state.logs.pop();
	renderLogs();
}

// ----------------------------------------------------
// ANALYTICS CHARTS (CHARTJS INTEGRATION)
// ----------------------------------------------------
function initializeDashboardCharts() {
	if (state.charts.activations) state.charts.activations.destroy();
	if (state.charts.revenue) state.charts.revenue.destroy();
	
	const ctxLine = document.getElementById('activationsChart').getContext('2d');
	state.charts.activations = new Chart(ctxLine, {
		type: 'line',
		data: {
			labels: ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun'],
			datasets: [{
				label: 'Domain Registrations',
				data: [12, 19, 26, 32, 40, 48],
				borderColor: '#2563eb',
				backgroundColor: 'rgba(37, 99, 235, 0.15)',
				borderWidth: 3,
				fill: true,
				tension: 0.4
			}]
		},
		options: {
			responsive: true,
			maintainAspectRatio: false,
			plugins: { legend: { display: false } },
			scales: {
				y: { grid: { color: '#24324f' }, ticks: { color: '#94a3b8' } },
				x: { grid: { display: false }, ticks: { color: '#94a3b8' } }
			}
		}
	});

	const ctxPie = document.getElementById('revenuePieChart').getContext('2d');
	state.charts.revenue = new Chart(ctxPie, {
		type: 'doughnut',
		data: getPieChartData(),
		options: {
			responsive: true,
			maintainAspectRatio: false,
			plugins: {
				legend: {
					position: 'bottom',
					labels: { color: '#94a3b8', font: { family: 'Inter', size: 11 } }
				}
			},
			cutout: '70%'
		}
	});
}

function getPieChartData() {
	let std = 0, dev = 0, ent = 0;
	state.licenses.forEach(l => {
		if (l.status === 'active') {
			if (l.plan_tier === 'Standard SaaS') std++;
			else if (l.plan_tier === 'Developer SaaS') dev++;
			else if (l.plan_tier === 'Enterprise SaaS') ent++;
		}
	});
	
	return {
		labels: ['Standard ($199)', 'Developer ($499)', 'Enterprise ($999)'],
		datasets: [{
			data: [std * 199, dev * 499, ent * 999],
			backgroundColor: ['#3b82f6', '#10b981', '#f59e0b'],
			borderWidth: 0
		}]
	};
}

function updateChartsData() {
	if (!state.charts.revenue) return;
	
	state.charts.revenue.data = getPieChartData();
	state.charts.revenue.update();
	
	if (state.charts.activations) {
		const activeCount = state.licenses.filter(l => l.status === 'active').length;
		state.charts.activations.data.datasets[0].data[5] = activeCount + 30;
		state.charts.activations.update();
	}
}

// ----------------------------------------------------
// TICKET SERVER QUERIES & RENDERERS
// ----------------------------------------------------
function queryServerTickets() {
	fetch(`${state.serverUrl}/wp-json/aeropaywall/v1/tickets/list`, {
		method: 'POST',
		headers: Object.assign({ 'Content-Type': 'application/json' }, authHeaders()),
		body: JSON.stringify({ license_key: 'all_probe' })
	})
	.then(res => res.json())
	.then(data => {
		if (data && Array.isArray(data.tickets)) {
			state.tickets = data.tickets;
		}
		renderAdminTicketsTable();
	})
	.catch(() => {
		state.tickets = [...mockTickets];
		renderAdminTicketsTable();
	});
}

function queryCustomerTickets() {
	fetch(`${state.serverUrl}/wp-json/aeropaywall/v1/tickets/list`, {
		method: 'POST',
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify({ license_key: state.customerKey })
	})
	.then(res => res.json())
	.then(data => {
		if (data && Array.isArray(data.tickets)) {
			state.tickets = data.tickets;
		}
		renderCustomerTicketsTable();
	})
	.catch(() => {
		state.tickets = mockTickets.filter(t => t.license_key === state.customerKey);
		renderCustomerTicketsTable();
	});
}

function renderCustomerProfile() {
	const lic = state.customerLicense;
	DOM.custDomain.textContent = lic.client_domain || 'my-site.com';
	DOM.custKey.textContent = state.customerKey;
	DOM.custPlan.textContent = lic.plan_tier || 'Standard SaaS';
	DOM.custExpiry.textContent = lic.expire_date ? lic.expire_date.split(' ')[0] : 'N/A';
	DOM.custStatus.textContent = lic.status || 'active';
	
	const statusColor = (lic.status === 'active') ? '#10b981' : '#ef4444';
	DOM.custStatus.style.color = statusColor;
}

function renderCustomerTicketsTable() {
	DOM.customerTicketsTableBody.innerHTML = '';
	
	const myTickets = state.tickets;
	
	if (myTickets.length === 0) {
		DOM.customerTicketsTableBody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:#64748b; font-style:italic; padding:20px;">No support tickets logged.</td></tr>';
		return;
	}
	
	myTickets.forEach(t => {
		const row = document.createElement('tr');
		row.innerHTML = `
			<td><code>#${t.id}</code></td>
			<td><strong>${t.subject}</strong><br><span style="color:#64748b; font-size:11px;">${t.description}</span></td>
			<td><span class="status-pill priority-${t.priority}">${t.priority}</span></td>
			<td><span class="status-pill status-${t.status === 'open' ? 'active' : (t.status === 'replied' ? 'expired' : 'inactive')}">${t.status}</span></td>
			<td>
				${t.admin_reply ? `<div style="background:#0f172a; padding:8px; border-left:3px solid #10b981; border-radius:4px; font-style:italic; line-height:1.3;">${t.admin_reply}</div>` : '<span style="color:#64748b; font-style:italic;">Pending reply</span>'}
			</td>
		`;
		DOM.customerTicketsTableBody.appendChild(row);
	});
}

function renderAdminTicketsTable() {
	DOM.adminTicketsTableBody.innerHTML = '';
	
	if (state.tickets.length === 0) {
		DOM.adminTicketsTableBody.innerHTML = '<tr><td colspan="7" style="text-align:center; color:#64748b; font-style:italic; padding:30px;">No support tickets logged.</td></tr>';
		return;
	}
	
	state.tickets.forEach(t => {
		const row = document.createElement('tr');
		row.innerHTML = `
			<td><code>#${t.id}</code></td>
			<td>${t.created_at.split(' ')[0]}</td>
			<td><strong>${t.client_domain}</strong></td>
			<td><strong>${t.subject}</strong><br><span style="color:#64748b; font-size:11px;">${t.description}</span></td>
			<td><span class="status-pill priority-${t.priority}">${t.priority}</span></td>
			<td><span class="status-pill status-${t.status === 'open' ? 'active' : (t.status === 'replied' ? 'expired' : 'inactive')}">${t.status}</span></td>
			<td>
				<div class="table-actions">
					<button class="action-btn" onclick="openReplyModal(${t.id})">Reply</button>
					<button class="action-btn action-delete" onclick="closeTicket(${t.id})">Close</button>
				</div>
			</td>
		`;
		DOM.adminTicketsTableBody.appendChild(row);
	});
}

// ----------------------------------------------------
// TICKET ACTIONS & SUBMISSIONS
// ----------------------------------------------------
function handleCustomerTicketSubmit(e) {
	e.preventDefault();
	
	const subject = DOM.custSubject.value.trim();
	const priority = DOM.custPriority.value;
	const desc = DOM.custDesc.value.trim();
	const domain = DOM.custDomain.textContent;
	
	if (state.isDemo) {
		const newTicket = {
			id: state.tickets.length + 101,
			license_key: state.customerKey,
			client_domain: domain,
			subject: subject,
			description: desc,
			priority: priority,
			status: 'open',
			created_at: new Date().toISOString().replace('T', ' ').split('.')[0],
			admin_reply: ''
		};
		state.tickets.push(newTicket);
		mockTickets.push(newTicket);
		
		alert('Support ticket submitted successfully (Demo Mode)!');
		DOM.custSubject.value = '';
		DOM.custDesc.value = '';
		renderCustomerTicketsTable();
	} else {
		fetch(`${state.serverUrl}/wp-json/aeropaywall/v1/tickets/create`, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({
				license_key: state.customerKey,
				client_domain: domain,
				subject: subject,
				description: desc,
				priority: priority
			})
		})
		.then(res => res.json())
		.then(data => {
			if (data.success) {
				alert('Support ticket submitted successfully!');
				DOM.custSubject.value = '';
				DOM.custDesc.value = '';
				queryCustomerTickets();
			} else {
				alert(data.message || 'Failed to submit support ticket.');
			}
		})
		.catch(() => alert('Failed to connect to licensing server.'));
	}
}

window.openReplyModal = function(id) {
	const t = state.tickets.find(tick => tick.id === id);
	if (!t) return;
	
	DOM.replyTicketId.value = t.id;
	DOM.replyTicketMeta.textContent = `Domain: ${t.client_domain} | Key: ${t.license_key}`;
	DOM.replyTicketDesc.textContent = t.description;
	DOM.adminReplyText.value = t.admin_reply || '';
	
	DOM.replyTicketModal.classList.add('show');
};

function handleAdminReplySubmit(e) {
	e.preventDefault();
	
	const id = parseInt(DOM.replyTicketId.value);
	const reply = DOM.adminReplyText.value.trim();
	
	if (state.isDemo) {
		const t = state.tickets.find(tick => tick.id === id);
		if (t) {
			t.admin_reply = reply;
			t.status = 'replied';
			alert('Reply sent successfully (Demo Mode)!');
			DOM.replyTicketModal.classList.remove('show');
			renderAdminTicketsTable();
		}
	} else {
		fetch(`${state.serverUrl}/wp-json/aeropaywall/v1/tickets/reply`, {
			method: 'POST',
			headers: Object.assign({ 'Content-Type': 'application/json' }, authHeaders()),
			body: JSON.stringify({
				ticket_id: id,
				admin_reply: reply
			})
		})
		.then(res => res.json())
		.then(data => {
			if (data.success) {
				alert('Reply posted successfully!');
				DOM.replyTicketModal.classList.remove('show');
				queryServerTickets();
			} else {
				alert(data.message || 'Failed to send reply.');
			}
		})
		.catch(() => alert('Connection error.'));
	}
}

window.closeTicket = function(id) {
	if (!confirm('Are you sure you want to close this ticket?')) return;
	
	if (state.isDemo) {
		const t = state.tickets.find(tick => tick.id === id);
		if (t) {
			t.status = 'closed';
			renderAdminTicketsTable();
		}
	} else {
		fetch(`${state.serverUrl}/wp-json/aeropaywall/v1/tickets/reply`, {
			method: 'POST',
			headers: Object.assign({ 'Content-Type': 'application/json' }, authHeaders()),
			body: JSON.stringify({
				ticket_id: id,
				admin_reply: '[Closed by Admin]'
			})
		})
		.then(() => {
			queryServerTickets();
		});
	}
};
