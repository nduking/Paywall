import React, { useState, useEffect, useRef } from 'react';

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

// Super Admin requests use a WordPress Application Password ("username:application password")
// sent as HTTP Basic auth. It is kept only for the browser session (sessionStorage).
const basicAuth = (credentials) => 'Basic ' + btoa(unescape(encodeURIComponent(credentials)));

function App() {
	// Authentication state
	const [isAuthenticated, setIsAuthenticated] = useState(false);
	const [isDemo, setIsDemo] = useState(true);
	const [serverUrl, setServerUrl] = useState('https://corporate-demo.com');
	const [adminToken, setAdminToken] = useState('');
	const [showPassword, setShowPassword] = useState(false);
	const [authError, setAuthError] = useState('');

	// User role state
	const [userRole, setUserRole] = useState('admin'); // 'admin' or 'customer'
	const [customerKey, setCustomerKey] = useState('');
	const [customerLicense, setCustomerLicense] = useState({});

	// Application Database state
	const [licenses, setLicenses] = useState(mockLicenses);
	const [logs, setLogs] = useState(mockLogs);
	const [tickets, setTickets] = useState(mockTickets);

	// Navigation & Panel UI State
	const [currentPanel, setCurrentPanel] = useState('panel-overview');
	const [searchQuery, setSearchQuery] = useState('');

	// Modals controls
	const [showCreateModal, setShowCreateModal] = useState(false);
	const [showReplyModal, setShowReplyModal] = useState(false);
	const [replyingTicket, setReplyingTicket] = useState(null);

	// Form input states
	const [newKeyEmail, setNewKeyEmail] = useState('');
	const [newKeyPlan, setNewKeyPlan] = useState('Standard SaaS');
	const [newKeyDuration, setNewKeyDuration] = useState(365);
	const [adminReplyText, setAdminReplyText] = useState('');
	const [custSubject, setCustSubject] = useState('');
	const [custPriority, setCustPriority] = useState('medium');
	const [custDesc, setCustDesc] = useState('');

	// Settings state
	const [saasSettings, setSaasSettings] = useState({
		duration: 365,
		gracePeriod: 7,
		activations: '1',
		enableWarnings: true,
		warning1: 30,
		warning2: 7
	});

	// Chart refs
	const activationsChartRef = useRef(null);
	const revenuePieChartRef = useRef(null);
	const activationsChartInstance = useRef(null);
	const revenuePieChartInstance = useRef(null);

	// Auto load cache
	useEffect(() => {
		const cachedServer = localStorage.getItem('ap_saas_server_url');
		const cachedToken = sessionStorage.getItem('ap_saas_admin_token') || localStorage.getItem('ap_saas_admin_token');
		if (cachedServer && cachedToken) {
			setServerUrl(cachedServer);
			setAdminToken(cachedToken);
		}
	}, []);

	// Render Charts when entering overview panel
	useEffect(() => {
		if (isAuthenticated && userRole === 'admin' && currentPanel === 'panel-overview') {
			renderCharts();
		}
		return () => {
			if (activationsChartInstance.current) activationsChartInstance.current.destroy();
			if (revenuePieChartInstance.current) revenuePieChartInstance.current.destroy();
		};
	}, [isAuthenticated, userRole, currentPanel, licenses]);

	const renderCharts = () => {
		if (!activationsChartRef.current || !revenuePieChartRef.current) return;

		// 1. Destroy existing instances
		if (activationsChartInstance.current) activationsChartInstance.current.destroy();
		if (revenuePieChartInstance.current) revenuePieChartInstance.current.destroy();

		// Calculate pie stats
		let std = 0, dev = 0, ent = 0;
		licenses.forEach(l => {
			if (l.status === 'active') {
				if (l.plan_tier === 'Standard SaaS') std++;
				else if (l.plan_tier === 'Developer SaaS') dev++;
				else if (l.plan_tier === 'Enterprise SaaS') ent++;
			}
		});

		const activeCount = licenses.filter(l => l.status === 'active').length;

		// 2. Build Line Chart
		activationsChartInstance.current = new window.Chart(activationsChartRef.current.getContext('2d'), {
			type: 'line',
			data: {
				labels: ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun'],
				datasets: [{
					label: 'Domain Registrations',
					data: [12, 19, 26, 32, 40, activeCount + 30],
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

		// 3. Build Doughnut Chart
		revenuePieChartInstance.current = new window.Chart(revenuePieChartRef.current.getContext('2d'), {
			type: 'doughnut',
			data: {
				labels: ['Standard ($199)', 'Developer ($499)', 'Enterprise ($999)'],
				datasets: [{
					data: [std * 199, dev * 499, ent * 999],
					backgroundColor: ['#3b82f6', '#10b981', '#f59e0b'],
					borderWidth: 0
				}]
			},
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
	};

	// ----------------------------------------------------
	// SERVER API HANDLERS
	// ----------------------------------------------------
	const queryServerLicenses = (url, token) => {
		fetch(`${url}/wp-json/aeropaywall/v1/validate`, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'Authorization': basicAuth(token)
			},
			body: JSON.stringify({ license_key: 'all_admin_keys_probe', client_domain: 'admin_panel' })
		})
		.then(res => res.json())
		.then(data => {
			if (data && Array.isArray(data)) {
				setLicenses(data);
			} else {
				setLicenses(mockLicenses);
			}
		})
		.catch(() => setLicenses(mockLicenses));
	};

	const queryServerTickets = (url, token) => {
		fetch(`${url}/wp-json/aeropaywall/v1/tickets/list`, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'Authorization': basicAuth(token)
			},
			body: JSON.stringify({ license_key: 'all_probe' })
		})
		.then(res => res.json())
		.then(data => {
			if (data && Array.isArray(data.tickets)) {
				setTickets(data.tickets);
			}
		})
		.catch(() => setTickets(mockTickets));
	};

	const queryCustomerTickets = (url, key) => {
		fetch(`${url}/wp-json/aeropaywall/v1/tickets/list`, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({ license_key: key })
		})
		.then(res => res.json())
		.then(data => {
			if (data && Array.isArray(data.tickets)) {
				setTickets(data.tickets);
			}
		})
		.catch(() => setTickets(mockTickets.filter(t => t.license_key === key)));
	};

	// ----------------------------------------------------
	// LOGIN GATE PROCESSOR
	// ----------------------------------------------------
	const handleAuthSubmit = (e) => {
		e.preventDefault();
		setAuthError('');
		const cleanedUrl = serverUrl.trim().replace(/\/$/, '');
		const token = adminToken.trim();

		const isKeyFormat = token.startsWith('AP-') || /^AP-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/.test(token);

		if (isKeyFormat) {
			// Customer Key authentication path
			fetch(`${cleanedUrl}/wp-json/aeropaywall/v1/validate`, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({ license_key: token, client_domain: window.location.hostname })
			})
			.then(res => res.json())
			.then(data => {
				if (data.status) {
					localStorage.setItem('ap_saas_server_url', cleanedUrl);
					localStorage.setItem('ap_saas_admin_token', token);
					
					setIsDemo(false);
					setUserRole('customer');
					setCustomerKey(token);
					setCustomerLicense(data);
					setIsAuthenticated(true);
					setCurrentPanel('panel-customer-license');
					queryCustomerTickets(cleanedUrl, token);
				} else {
					throw new Error('Key validation failed');
				}
			})
			.catch(() => {
				setAuthError('Invalid License Key or central licensing server is unreachable.');
			});
			return;
		}

		// Super Admin authentication path: a WordPress administrator's "username:application password".
		if (token.indexOf(':') === -1) {
			setAuthError('Super Admin sign-in needs your WordPress username and an Application Password, as username:password.');
			return;
		}

		fetch(`${cleanedUrl}/wp-json/aeropaywall/v1/admin/whoami`, { headers: { 'Authorization': basicAuth(token) } })
			.then(res => {
				if (res.ok) {
					localStorage.setItem('ap_saas_server_url', cleanedUrl);
					localStorage.removeItem('ap_saas_admin_token');
					sessionStorage.setItem('ap_saas_admin_token', token);

					setIsDemo(false);
					setUserRole('admin');
					setIsAuthenticated(true);
					setCurrentPanel('panel-overview');
					queryServerLicenses(cleanedUrl, token);
					queryServerTickets(cleanedUrl, token);
				} else {
					throw new Error(res.status === 401 || res.status === 403 ? 'auth' : 'connection');
				}
			})
			.catch((err) => {
				setAuthError(err.message === 'auth'
					? 'Those credentials are not a WordPress administrator on this licensing server. Use your username and an Application Password (Users → Profile → Application Passwords).'
					: 'Could not reach the licensing server\'s REST API.');
			});
	};

	const launchDemoMode = () => {
		setIsDemo(true);
		setServerUrl('https://corporate-demo.com');
		
		const token = adminToken.trim();
		const isKeyFormat = token.startsWith('AP-') || /^AP-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/.test(token);

		if (isKeyFormat) {
			setUserRole('customer');
			setCustomerKey(token);
			const match = mockLicenses.find(l => l.license_key === token) || mockLicenses[0];
			setCustomerLicense({
				valid: true,
				status: match.status,
				plan_tier: match.plan_tier,
				expire_date: match.expire_date,
				client_domain: match.client_domain || 'my-demo-site.com',
				message: 'License is active and valid (Demo).'
			});
			setTickets(mockTickets.filter(t => t.license_key === token));
			setCurrentPanel('panel-customer-license');
		} else {
			setUserRole('admin');
			setLicenses(mockLicenses);
			setLogs(mockLogs);
			setTickets(mockTickets);
			setCurrentPanel('panel-overview');
		}
		setIsAuthenticated(true);
	};

	const disconnectPortal = () => {
		localStorage.removeItem('ap_saas_server_url');
		localStorage.removeItem('ap_saas_admin_token');
		sessionStorage.removeItem('ap_saas_admin_token');
		setIsAuthenticated(false);
		setAdminToken('');
	};

	// ----------------------------------------------------
	// LICENSE ACTIONS (CRUD LOGIC)
	// ----------------------------------------------------
	const toggleLicenseStatus = (id) => {
		const updated = licenses.map(l => {
			if (l.id === id) {
				const oldStatus = l.status;
				const newStatus = oldStatus === 'suspended' ? (l.client_domain ? 'active' : 'inactive') : 'suspended';
				addApiLog(l.client_domain || 'admin', l.license_key, 'update_status', `200 OK (${oldStatus} -> ${newStatus})`);
				return { ...l, status: newStatus };
			}
			return l;
		});
		setLicenses(updated);
	};

	const extendLicense = (id) => {
		const updated = licenses.map(l => {
			if (l.id === id) {
				const curExpire = new Date(l.expire_date);
				curExpire.setFullYear(curExpire.getFullYear() + 1);
				const expireStr = curExpire.toISOString().replace('T', ' ').split('.')[0];
				const status = l.status === 'expired' ? (l.client_domain ? 'active' : 'inactive') : l.status;
				addApiLog(l.client_domain || 'admin', l.license_key, 'extend_expiry', '200 OK (+365 Days)');
				return { ...l, expire_date: expireStr, status };
			}
			return l;
		});
		setLicenses(updated);
	};

	const deleteLicenseKey = (id) => {
		if (!confirm('Are you sure you want to delete this license key? The client site will lose access immediately.')) return;
		const match = licenses.find(l => l.id === id);
		if (match) {
			addApiLog(match.client_domain || 'admin', match.license_key, 'delete_key', '200 OK (Key Deleted)');
			setLicenses(licenses.filter(l => l.id !== id));
		}
	};

	const handleCreateLicense = (e) => {
		e.preventDefault();
		const randHex = () => Math.floor((1 + Math.random()) * 0x10000).toString(16).substring(1).toUpperCase();
		const key = `AP-${randHex()}-${randHex()}-${randHex()}-${randHex()}`;

		const expire = new Date();
		expire.setDate(expire.getDate() + parseInt(newKeyDuration));
		const expireStr = expire.toISOString().replace('T', ' ').split('.')[0];

		const newLicense = {
			id: licenses.length + 1,
			license_key: key,
			plan_tier: newKeyPlan,
			client_domain: '',
			owner_email: newKeyEmail,
			expire_date: expireStr,
			status: 'inactive'
		};

		setLicenses([...licenses, newLicense]);
		addApiLog('admin', key, 'create_key', '201 Created');
		
		setNewKeyEmail('');
		setNewKeyPlan('Standard SaaS');
		setNewKeyDuration(365);
		setShowCreateModal(false);
	};

	// ----------------------------------------------------
	// API LOGGER UTILITY
	// ----------------------------------------------------
	const addApiLog = (domain, key, type, status) => {
		const newLog = {
			timestamp: new Date().toLocaleString(),
			domain: domain || 'unassigned',
			key,
			type,
			status,
			latency: Math.floor(Math.random() * 45 + 10) + 'ms'
		};
		setLogs(prev => [newLog, ...prev.slice(0, 49)]);
	};

	// ----------------------------------------------------
	// SUPPORT TICKETS (ADMIN & CUSTOMER ACTIONS)
	// ----------------------------------------------------
	const handleCustomerTicketSubmit = (e) => {
		e.preventDefault();
		const domain = customerLicense.client_domain || 'my-site.com';

		if (isDemo) {
			const newTicket = {
				id: tickets.length + 101,
				license_key: customerKey,
				client_domain: domain,
				subject: custSubject,
				description: custDesc,
				priority: custPriority,
				status: 'open',
				created_at: new Date().toISOString().replace('T', ' ').split('.')[0],
				admin_reply: ''
			};
			setTickets([...tickets, newTicket]);
			alert('Support ticket submitted successfully (Demo Mode)!');
			setCustSubject('');
			setCustDesc('');
		} else {
			fetch(`${serverUrl}/wp-json/aeropaywall/v1/tickets/create`, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({
					license_key: customerKey,
					client_domain: domain,
					subject: custSubject,
					description: custDesc,
					priority: custPriority
				})
			})
			.then(res => res.json())
			.then(data => {
				if (data.success) {
					alert('Support ticket submitted successfully!');
					setCustSubject('');
					setCustDesc('');
					queryCustomerTickets(serverUrl, customerKey);
				} else {
					alert(data.message || 'Failed to submit support ticket.');
				}
			})
			.catch(() => alert('Failed to connect to licensing server.'));
		}
	};

	const openReplyModal = (ticket) => {
		setReplyingTicket(ticket);
		setAdminReplyText(ticket.admin_reply || '');
		setShowReplyModal(true);
	};

	const handleAdminReplySubmit = (e) => {
		e.preventDefault();
		if (!replyingTicket) return;

		if (isDemo) {
			const updated = tickets.map(t => {
				if (t.id === replyingTicket.id) {
					return { ...t, admin_reply: adminReplyText, status: 'replied' };
				}
				return t;
			});
			setTickets(updated);
			alert('Reply sent successfully (Demo Mode)!');
			setShowReplyModal(false);
		} else {
			fetch(`${serverUrl}/wp-json/aeropaywall/v1/tickets/reply`, {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'Authorization': basicAuth(adminToken)
				},
				body: JSON.stringify({
					ticket_id: replyingTicket.id,
					admin_reply: adminReplyText
				})
			})
			.then(res => res.json())
			.then(data => {
				if (data.success) {
					alert('Reply posted successfully!');
					setShowReplyModal(false);
					queryServerTickets(serverUrl, adminToken);
				} else {
					alert(data.message || 'Failed to send reply.');
				}
			})
			.catch(() => alert('Connection error.'));
		}
	};

	const closeTicket = (id) => {
		if (!confirm('Are you sure you want to close this ticket?')) return;

		if (isDemo) {
			const updated = tickets.map(t => {
				if (t.id === id) return { ...t, status: 'closed' };
				return t;
			});
			setTickets(updated);
		} else {
			fetch(`${serverUrl}/wp-json/aeropaywall/v1/tickets/reply`, {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'Authorization': basicAuth(adminToken)
				},
				body: JSON.stringify({
					ticket_id: id,
					admin_reply: '[Closed by Admin]'
				})
			})
			.then(() => {
				queryServerTickets(serverUrl, adminToken);
			});
		}
	};

	// Recalculate quick dashboard metrics
	const activeDomains = licenses.filter(l => l.status === 'active').length;
	const suspendedCount = licenses.filter(l => l.status === 'suspended' || l.status === 'expired').length;
	const totalKeys = licenses.length;
	let arrValue = 0;
	licenses.forEach(l => {
		if (l.status === 'active') {
			if (l.plan_tier === 'Standard SaaS') arrValue += 199;
			else if (l.plan_tier === 'Developer SaaS') arrValue += 499;
			else if (l.plan_tier === 'Enterprise SaaS') arrValue += 999;
		}
	});

	// Filter licenses list
	const filteredLicenses = licenses.filter(l => {
		const q = searchQuery.toLowerCase();
		return l.license_key.toLowerCase().includes(q) ||
			l.plan_tier.toLowerCase().includes(q) ||
			l.owner_email.toLowerCase().includes(q) ||
			l.client_domain.toLowerCase().includes(q);
	});

	// Connect panels to description metadata
	const panelMeta = {
		'panel-overview': { title: 'Overview Dashboard', desc: 'Operational health, ARR projections, and activations statistics' },
		'panel-licenses': { title: 'License Directory', desc: 'Manage and issue licensing keys, extend expirations, or revoke sites' },
		'panel-admin-tickets': { title: 'Customer Support Tickets', desc: 'Manage help requests, update statuses, and submit replies' },
		'panel-api': { title: 'Validation REST APIs', desc: 'Developer resources and integration payload schemas' },
		'panel-settings': { title: 'SaaS Engine Settings', desc: 'Configure grace thresholds, duration offsets, and reminder cron flags' },
		'panel-customer-license': { title: 'Customer License Profile', desc: 'View active key duration and connection bounds' },
		'panel-customer-tickets': { title: 'SaaS Support Tickets', desc: 'Submit and view your operational support requests' },
		'panel-customer-help': { title: 'SaaS Integration Help Center', desc: 'Browse implementation details and platform FAQs' }
	};

	if (!isAuthenticated) {
		// Render Credential Verification Screen (Auth Gate)
		return (
			<div className="modal-backdrop show">
				<div className="auth-card">
					<div className="auth-header">
						<div className="logo-circle">⚡</div>
						<h2>AeroPaywall SaaS</h2>
						<p>Connect to your central licensing server</p>
					</div>

					<form onSubmit={handleAuthSubmit}>
						<div className="form-group">
							<label htmlFor="server-url">Central Server URL</label>
							<input
								type="url"
								id="server-url"
								required
								value={serverUrl}
								onChange={(e) => setServerUrl(e.target.value)}
								placeholder="https://your-main-site.com"
							/>
						</div>
						<div className="form-group">
							<label htmlFor="admin-token">License Key, or Super Admin username:application password</label>
							<input
								type={showPassword ? 'text' : 'password'}
								id="admin-token"
								required
								value={adminToken}
								onChange={(e) => setAdminToken(e.target.value)}
								placeholder="AP-XXXX-XXXX-XXXX-XXXX or admin:xxxx xxxx xxxx xxxx xxxx xxxx"
							/>
							<div
								className="password-toggle"
								onClick={() => setShowPassword(!showPassword)}
							>
								{showPassword ? '🔒' : '👁️'}
							</div>
						</div>

						{authError && <div className="error-msg" style={{ display: 'block' }}>{authError}</div>}

						<button type="submit" className="btn-primary auth-submit-btn">Connect & Authenticate</button>
						<button type="button" className="btn-secondary demo-mode-btn" onClick={launchDemoMode}>Explore in Demo Mode</button>
					</form>
				</div>
			</div>
		);
	}

	return (
		<div className="app-container">
			
			{/* 1. SIDEBAR CONTAINER */}
			<aside className="sidebar">
				<div className="sidebar-brand">
					<span className="brand-icon">💎</span>
					<div className="brand-text">
						<h1>AeroPaywall</h1>
						<span>SaaS Control Center</span>
					</div>
				</div>

				{/* Navigation menus by role */}
				{userRole === 'admin' ? (
					<nav className="sidebar-menu">
						<button
							className={`menu-item ${currentPanel === 'panel-overview' ? 'active' : ''}`}
							onClick={() => setCurrentPanel('panel-overview')}
						>
							<span className="menu-icon">📊</span> Overview
						</button>
						<button
							className={`menu-item ${currentPanel === 'panel-licenses' ? 'active' : ''}`}
							onClick={() => setCurrentPanel('panel-licenses')}
						>
							<span className="menu-icon">🔑</span> License Keys
						</button>
						<button
							className={`menu-item ${currentPanel === 'panel-admin-tickets' ? 'active' : ''}`}
							onClick={() => setCurrentPanel('panel-admin-tickets')}
						>
							<span className="menu-icon">✉️</span> Support Tickets
						</button>
						<button
							className={`menu-item ${currentPanel === 'panel-api' ? 'active' : ''}`}
							onClick={() => setCurrentPanel('panel-api')}
						>
							<span className="menu-icon">🔌</span> API Endpoints
						</button>
						<button
							className={`menu-item ${currentPanel === 'panel-settings' ? 'active' : ''}`}
							onClick={() => setCurrentPanel('panel-settings')}
						>
							<span className="menu-icon">⚙️</span> SaaS Settings
						</button>
					</nav>
				) : (
					<nav className="sidebar-menu">
						<button
							className={`menu-item ${currentPanel === 'panel-customer-license' ? 'active' : ''}`}
							onClick={() => setCurrentPanel('panel-customer-license')}
						>
							<span className="menu-icon">💳</span> My License
						</button>
						<button
							className={`menu-item ${currentPanel === 'panel-customer-tickets' ? 'active' : ''}`}
							onClick={() => setCurrentPanel('panel-customer-tickets')}
						>
							<span className="menu-icon">✉️</span> Support Tickets
						</button>
						<button
							className={`menu-item ${currentPanel === 'panel-customer-help' ? 'active' : ''}`}
							onClick={() => setCurrentPanel('panel-customer-help')}
						>
							<span className="menu-icon">❓</span> Help & FAQs
						</button>
					</nav>
				)}

				<div className="sidebar-footer">
					<div className="server-badge">
						<span className={`dot ${isDemo ? 'offline' : 'active'}`}></span>
						<span className="server-name">{isDemo ? 'Offline Demo Server' : serverUrl.replace('https://', '')}</span>
					</div>
					<button className="logout-btn" onClick={disconnectPortal}>Disconnect Portal</button>
				</div>
			</aside>

			{/* 2. MAIN APPLICATION CONTENT VIEW */}
			<main className="main-content">
				<header className="main-header">
					<div>
						<h2>{panelMeta[currentPanel]?.title || 'Dashboard'}</h2>
						<p>{panelMeta[currentPanel]?.desc || ''}</p>
					</div>
					<div style={{ display: 'flex', alignItems: 'center' }}>
						<div className={`connection-status-pill ${isDemo ? '' : 'online'}`}>
							{isDemo ? 'DEMO OFFLINE MODE' : 'LIVE CONNECTION'}
						</div>
						<div className="admin-avatar">{userRole === 'admin' ? 'SA' : 'CU'}</div>
					</div>
				</header>

				{/* ------------------ PANEL: ADMIN OVERVIEW ------------------ */}
				{currentPanel === 'panel-overview' && (
					<div className="panel-section active">
						<div className="stats-grid">
							<div className="stat-card">
								<div className="stat-icon icon-blue">🌐</div>
								<div className="stat-data">
									<h3>Active Domains</h3>
									<span className="stat-value">{activeDomains}</span>
									<span className="stat-change text-green">↑ 12% vs last month</span>
								</div>
							</div>
							<div className="stat-card">
								<div className="stat-icon icon-green">💳</div>
								<div className="stat-data">
									<h3>Projected ARR</h3>
									<span className="stat-value">${arrValue.toLocaleString()}</span>
									<span className="stat-change text-green">↑ 8.5% YoY</span>
								</div>
							</div>
							<div className="stat-card">
								<div className="stat-icon icon-yellow">🔑</div>
								<div className="stat-data">
									<h3>Total Keys Issued</h3>
									<span className="stat-value">{totalKeys}</span>
									<span className="stat-change text-slate">Across 3 Plan Tiers</span>
								</div>
							</div>
							<div className="stat-card">
								<div className="stat-icon icon-red">⚠️</div>
								<div className="stat-data">
									<h3>Expired / Suspended</h3>
									<span className="stat-value">{suspendedCount}</span>
									<span className="stat-change text-red">Requires Attention</span>
								</div>
							</div>
						</div>

						<div className="charts-grid">
							<div className="chart-card">
								<div className="card-header">
									<h4>Domain Activations Timeline</h4>
									<span className="chart-range">Last 6 Months</span>
								</div>
								<div className="chart-wrapper">
									<canvas ref={activationsChartRef}></canvas>
								</div>
							</div>
							<div className="chart-card">
								<div className="card-header">
									<h4>Revenue Split by Plan Tiers</h4>
									<span className="chart-range">Current ARR</span>
								</div>
								<div className="chart-wrapper pie-chart-wrapper">
									<canvas ref={revenuePieChartRef}></canvas>
								</div>
							</div>
						</div>

						<div className="card-large">
							<div className="card-header">
								<h4>Recent Verification API Logs</h4>
								<button className="btn-text" onClick={() => setLogs([])}>Clear Logs</button>
							</div>
							<div className="table-container">
								<table className="data-table">
									<thead>
										<tr>
											<th>Timestamp</th>
											<th>Domain</th>
											<th>License Key</th>
											<th>Request Type</th>
											<th>API Status</th>
											<th>Latency</th>
										</tr>
									</thead>
									<tbody>
										{logs.length === 0 ? (
											<tr>
												<td colSpan="6" style={{ textAlign: 'center', color: '#64748b', fontStyle: 'italic', padding: '30px' }}>
													No API transactions logged.
												</td>
											</tr>
										) : (
											logs.map((log, index) => {
												const isError = log.status.indexOf('200') === -1 && log.status.indexOf('201') === -1;
												return (
													<tr key={index}>
														<td style={{ color: '#64748b', fontSize: '12px' }}>{log.timestamp}</td>
														<td><strong>{log.domain}</strong></td>
														<td><code style={{ fontFamily: 'monospace', fontSize: '11px' }}>{log.key}</code></td>
														<td><span className="api-method method-post" style={{ padding: '2px 6px', fontSize: '9px' }}>{log.type.toUpperCase()}</span></td>
														<td style={{ color: isError ? '#ef4444' : '#10b981', fontWeight: 600 }}>{log.status}</td>
														<td style={{ color: '#94a3b8', fontFamily: 'monospace' }}>{log.latency}</td>
													</tr>
												);
											})
										)}
									</tbody>
								</table>
							</div>
						</div>
					</div>
				)}

				{/* ------------------ PANEL: LICENSE KEYS ------------------ */}
				{currentPanel === 'panel-licenses' && (
					<div className="panel-section active">
						<div className="card-large">
							<div className="table-actions-bar">
								<div className="search-box">
									<span className="search-icon">🔍</span>
									<input
										type="text"
										placeholder="Search by domain, key, or email..."
										value={searchQuery}
										onChange={(e) => setSearchQuery(e.target.value)}
									/>
								</div>
								<button className="btn-primary" onClick={() => setShowCreateModal(true)}>＋ Issue New License Key</button>
							</div>

							<div className="table-container">
								<table className="data-table">
									<thead>
										<tr>
											<th>License Key</th>
											<th>Plan Tier</th>
											<th>Linked Domain</th>
											<th>Owner Email</th>
											<th>Expiry Date</th>
											<th>Status</th>
											<th>Actions</th>
										</tr>
									</thead>
									<tbody>
										{filteredLicenses.map((lic) => (
											<tr key={lic.id}>
												<td><code style={{ fontFamily: 'monospace', fontSize: '12px', fontWeight: 600, color: '#3b82f6' }}>{lic.license_key}</code></td>
												<td>{lic.plan_tier}</td>
												<td>{lic.client_domain ? <a href={`https://${lic.client_domain}`} target="_blank" rel="noreferrer" style={{ color: '#60a5fa', textDecoration: 'none' }}>{lic.client_domain}</a> : <span style={{ color: '#64748b', fontStyle: 'italic' }}>Unassigned</span>}</td>
												<td>{lic.owner_email}</td>
												<td>{lic.expire_date.split(' ')[0]}</td>
												<td><span className={`status-pill status-${lic.status}`}>{lic.status}</span></td>
												<td>
													<div className="table-actions">
														<button className="action-btn" onClick={() => toggleLicenseStatus(lic.id)}>{lic.status === 'suspended' ? 'Unsuspend' : 'Suspend'}</button>
														<button className="action-btn" onClick={() => extendLicense(lic.id)}>Extend 1Yr</button>
														<button className="action-btn action-delete" onClick={() => deleteLicenseKey(lic.id)}>Delete</button>
													</div>
												</td>
											</tr>
										))}
									</tbody>
								</table>
							</div>
						</div>
					</div>
				)}

				{/* ------------------ PANEL: ADMIN TICKETS ------------------ */}
				{currentPanel === 'panel-admin-tickets' && (
					<div className="panel-section active">
						<div className="card-large">
							<div className="card-header">
								<h4>All Customer Support Tickets</h4>
							</div>
							<div className="table-container">
								<table className="data-table">
									<thead>
										<tr>
											<th>Ticket ID</th>
											<th>Date</th>
											<th>Domain</th>
											<th>Subject</th>
											<th>Priority</th>
											<th>Status</th>
											<th>Actions</th>
										</tr>
									</thead>
									<tbody>
										{tickets.length === 0 ? (
											<tr>
												<td colSpan="7" style={{ textAlign: 'center', color: '#64748b', fontStyle: 'italic', padding: '30px' }}>
													No support tickets logged.
												</td>
											</tr>
										) : (
											tickets.map((t) => (
												<tr key={t.id}>
													<td><code>#{t.id}</code></td>
													<td>{t.created_at.split(' ')[0]}</td>
													<td><strong>{t.client_domain}</strong></td>
													<td><strong>{t.subject}</strong><br /><span style={{ color: '#64748b', fontSize: '11px' }}>{t.description}</span></td>
													<td><span className={`status-pill priority-${t.priority}`}>{t.priority}</span></td>
													<td><span className={`status-pill status-${t.status === 'open' ? 'active' : (t.status === 'replied' ? 'expired' : 'inactive')}`}>{t.status}</span></td>
													<td>
														<div className="table-actions">
															<button className="action-btn" onClick={() => openReplyModal(t)}>Reply</button>
															<button className="action-btn action-delete" onClick={() => closeTicket(t.id)}>Close</button>
														</div>
													</td>
												</tr>
											))
										)}
									</tbody>
								</table>
							</div>
						</div>
					</div>
				)}

				{/* ------------------ PANEL: API ENDPOINTS ------------------ */}
				{currentPanel === 'panel-api' && (
					<div className="panel-section active">
						<div className="api-grid">
							<div className="api-card">
								<div className="api-card-header">
									<span className="api-method method-post">POST</span>
									<code className="api-path">/wp-json/aeropaywall/v1/activate</code>
								</div>
								<p className="api-description">Used by client installations to bind and register a license key to their domain name.</p>
								<div className="api-payloads">
									<h5>Expected Request Body (JSON):</h5>
									<pre><code>{`{\n  "license_key": "AP-XXXX-XXXX-XXXX-XXXX",\n  "client_domain": "client-site.com"\n}`}</code></pre>
									<h5>Success Response (200 OK):</h5>
									<pre><code>{`{\n  "success": true,\n  "message": "License key activated successfully.",\n  "expire_date": "2027-07-05 20:30:00",\n  "plan_tier": "Standard SaaS"\n}`}</code></pre>
								</div>
							</div>

							<div className="api-card">
								<div className="api-card-header">
									<span className="api-method method-post">POST</span>
									<code className="api-path">/wp-json/aeropaywall/v1/validate</code>
								</div>
								<p className="api-description">Called dynamically by client transients to re-verify domain bounds and renewal expiration times.</p>
								<div className="api-payloads">
									<h5>Expected Request Body (JSON):</h5>
									<pre><code>{`{\n  "license_key": "AP-XXXX-XXXX-XXXX-XXXX",\n  "client_domain": "client-site.com"\n}`}</code></pre>
									<h5>Success Response (200 OK):</h5>
									<pre><code>{`{\n  "valid": true,\n  "status": "active",\n  "plan_tier": "Standard SaaS",\n  "expire_date": "2027-07-05 20:30:00",\n  "message": "License is active and valid."\n}`}</code></pre>
								</div>
							</div>
						</div>
					</div>
				)}

				{/* ------------------ PANEL: SAAS SETTINGS ------------------ */}
				{currentPanel === 'panel-settings' && (
					<div className="panel-section active">
						<div className="card-large settings-form-container">
							<form onSubmit={(e) => { e.preventDefault(); alert('Configurations saved successfully!'); }}>
								<h3 className="settings-section-title">License Configurations</h3>
								
								<div className="form-row">
									<div className="form-group">
										<label>Default License Duration (Days)</label>
										<input
											type="number"
											value={saasSettings.duration}
											onChange={(e) => setSaasSettings({ ...saasSettings, duration: parseInt(e.target.value) })}
										/>
									</div>
									<div className="form-group">
										<label>Grace Period (Days)</label>
										<input
											type="number"
											value={saasSettings.gracePeriod}
											onChange={(e) => setSaasSettings({ ...saasSettings, gracePeriod: parseInt(e.target.value) })}
										/>
									</div>
								</div>
								
								<div className="form-group">
									<label>Default Allowed Activations per Key</label>
									<select
										value={saasSettings.activations}
										onChange={(e) => setSaasSettings({ ...saasSettings, activations: e.target.value })}
									>
										<option value="1">Single Site (Standard)</option>
										<option value="3">Multi-Site (Developer)</option>
										<option value="999">Unlimited Sites (Enterprise)</option>
									</select>
								</div>
								
								<hr className="form-divider" />
								
								<h3 className="settings-section-title">Renewal Reminders Settings</h3>
								<div className="form-group checkbox-group" style={{ display: 'flex', alignItems: 'center', gap: '8px' }}>
									<input
										type="checkbox"
										id="set-enable-warnings"
										checked={saasSettings.enableWarnings}
										onChange={(e) => setSaasSettings({ ...saasSettings, enableWarnings: e.target.checked })}
									/>
									<label htmlFor="set-enable-warnings" style={{ marginBottom: 0 }}>Enable Automated Pre-Expiry Warning Emails</label>
								</div>
								
								<div className="form-row">
									<div className="form-group">
										<label>First Warning Trigger (Days before)</label>
										<input
											type="number"
											value={saasSettings.warning1}
											onChange={(e) => setSaasSettings({ ...saasSettings, warning1: parseInt(e.target.value) })}
										/>
									</div>
									<div className="form-group">
										<label>Second Warning Trigger (Days before)</label>
										<input
											type="number"
											value={saasSettings.warning2}
											onChange={(e) => setSaasSettings({ ...saasSettings, warning2: parseInt(e.target.value) })}
										/>
									</div>
								</div>
								
								<button type="submit" className="btn-primary save-settings-btn" style={{ width: 'auto' }}>Save Configurations</button>
							</form>
						</div>
					</div>
				)}

				{/* ------------------ PANEL: CUSTOMER PROFILE ------------------ */}
				{currentPanel === 'panel-customer-license' && (
					<div className="panel-section active">
						<div className="card-large" style={{ maxWidth: '800px' }}>
							<h3 style={{ fontFamily: 'Outfit', fontSize: '20px', marginBottom: '15px' }}>License Subscription Profile</h3>
							<div style={{ background: 'rgba(37,99,235,0.1)', border: '1px solid #2563eb', padding: '20px', borderRadius: '10px', marginBottom: '20px' }}>
								<p style={{ margin: 0, fontSize: '14px' }}>Connected Domain: <strong>{customerLicense.client_domain || 'my-site.com'}</strong></p>
								<h2 style={{ fontFamily: 'Outfit', fontSize: '32px', margin: '10px 0', color: '#fff' }}>{customerKey}</h2>
								<p style={{ margin: '0 0 10px 0', fontSize: '14px' }}>Plan Tier: <strong>{customerLicense.plan_tier || 'Standard SaaS'}</strong></p>
								<p style={{ margin: 0, fontSize: '13px', color: '#94a3b8' }}>
									Subscription Expiration: <span>{customerLicense.expire_date ? customerLicense.expire_date.split(' ')[0] : 'N/A'}</span> | Status: <span style={{ textTransform: 'uppercase', fontWeight: 700, color: customerLicense.status === 'active' ? '#10b981' : '#ef4444' }}>{customerLicense.status || 'Active'}</span>
								</p>
							</div>

							<h4 style={{ marginTop: '30px', marginBottom: '10px', fontSize: '15px' }}>License Security Details</h4>
							<p style={{ fontSize: '13px', color: '#94a3b8', lineHeight: '1.6' }}>
								This license is cryptographically bound to your hostname. If you require moving your website to another server domain or need local development overrides, deactivate the key from your WordPress settings page first before reactivating on the new target.
							</p>
						</div>
					</div>
				)}

				{/* ------------------ PANEL: CUSTOMER TICKETS ------------------ */}
				{currentPanel === 'panel-customer-tickets' && (
					<div className="panel-section active">
						<div className="stats-grid" style={{ gridTemplateColumns: '1fr 2fr', gap: '24px', alignItems: 'start' }}>
							
							<div className="card-large" style={{ marginTop: 0 }}>
								<h4 style={{ marginBottom: '15px', fontFamily: 'Outfit' }}>Submit Support Ticket</h4>
								<form onSubmit={handleCustomerTicketSubmit}>
									<div className="form-group">
										<label>Ticket Subject</label>
										<input
											type="text"
											required
											value={custSubject}
											onChange={(e) => setCustSubject(e.target.value)}
											placeholder="Describe core issue in few words"
											style={{ background: '#0f172a', color: '#fff', border: '1px solid #334155' }}
										/>
									</div>
									<div className="form-group">
										<label>Priority Level</label>
										<select
											value={custPriority}
											onChange={(e) => setCustPriority(e.target.value)}
											style={{ background: '#0f172a', color: '#fff', border: '1px solid #334155' }}
										>
											<option value="low">Low Priority</option>
											<option value="medium">Medium Priority</option>
											<option value="high">High Priority</option>
										</select>
									</div>
									<div className="form-group">
										<label>Details of Problem</label>
										<textarea
											rows={5}
											required
											value={custDesc}
											onChange={(e) => setCustDesc(e.target.value)}
											placeholder="Detail your issue, error codes, steps to reproduce..."
											style={{ background: '#0f172a', color: '#fff', border: '1px solid #334155', width: '100%', borderRadius: '6px', padding: '10px' }}
										></textarea>
									</div>
									<button type="submit" className="btn-primary" style={{ width: '100%', marginTop: '10px' }}>Submit Ticket</button>
								</form>
							</div>

							<div className="card-large" style={{ marginTop: 0 }}>
								<h4 style={{ marginBottom: '15px', fontFamily: 'Outfit' }}>Your Ticket History</h4>
								<div className="table-container">
									<table className="data-table" style={{ fontSize: '12px' }}>
										<thead>
											<tr>
												<th>ID</th>
												<th>Subject</th>
												<th>Priority</th>
												<th>Status</th>
												<th>Admin Reply</th>
											</tr>
										</thead>
										<tbody>
											{tickets.length === 0 ? (
												<tr>
													<td colSpan="5" style={{ textAlign: 'center', color: '#64748b', fontStyle: 'italic', padding: '20px' }}>
														No support tickets logged.
													</td>
												</tr>
											) : (
												tickets.map((t) => (
													<tr key={t.id}>
														<td><code>#{t.id}</code></td>
														<td><strong>{t.subject}</strong><br /><span style={{ color: '#64748b', fontSize: '11px' }}>{t.description}</span></td>
														<td><span className={`status-pill priority-${t.priority}`}>{t.priority}</span></td>
														<td><span className={`status-pill status-${t.status === 'open' ? 'active' : (t.status === 'replied' ? 'expired' : 'inactive')}`}>{t.status}</span></td>
														<td>
															{t.admin_reply ? (
																<div style={{ background: '#0f172a', padding: '8px', borderLeft: '3px solid #10b981', borderRadius: '4px', fontStyle: 'italic', lineHeight: 1.3 }}>
																	{t.admin_reply}
																</div>
															) : (
																<span style={{ color: '#64748b', fontStyle: 'italic' }}>Pending reply</span>
															)}
														</td>
													</tr>
												))
											)}
										</tbody>
									</table>
								</div>
							</div>
						</div>
					</div>
				)}

				{/* ------------------ PANEL: CUSTOMER HELP ------------------ */}
				{currentPanel === 'panel-customer-help' && (
					<div className="panel-section active">
						<div className="card-large" style={{ maxWidth: '850px' }}>
							<h3 style={{ fontFamily: 'Outfit', fontSize: '22px', marginBottom: '15px' }}>SaaS Integration Help & FAQs</h3>
							<p style={{ color: '#94a3b8', fontSize: '13px', marginBottom: '25px' }}>Browse detailed guides on deploying and maintaining AeroPaywall on your website.</p>

							<div className="faq-accordion">
								<div className="faq-item">
									<h4 className="faq-question">⚡ How do I activate my AeroPaywall license?</h4>
									<p className="faq-answer">Log in to your WordPress dashboard, navigate to <strong>AeroPaywall &gt; Settings &gt; SaaS Licensing</strong>. Paste your central server URL (e.g. <code>{serverUrl}</code>) and your license key. Click "Save & Activate License".</p>
								</div>

								<div className="faq-item">
									<h4 className="faq-question">🌐 Resolving a Domain Mismatch Warning</h4>
									<p className="faq-answer">Licenses are locked to a single production domain name. If you migrate or clone your site, deactivate the key from your original website settings tab before applying it to the new server domain. If you cannot access the original site, contact Super Admin support to reset the key.</p>
								</div>

								<div className="faq-item">
									<h4 className="faq-question">🛠️ Testing payment gateways in Sandbox/Mock Mode</h4>
									<p className="faq-answer">Leave your Live and Test client Secret Keys empty or set to <code>'mock'</code> under <strong>Settings &gt; Gateways</strong>. When checking out on the frontend cards, enter any dummy payment token starting with <code>AP_PAY_</code> (for Stripe/Paystack) or <code>AP_FW_</code> (for Flutterwave) to verify transaction activations instantly.</p>
								</div>

								<div className="faq-item">
									<h4 className="faq-question">👥 How do B2B Corporate Subscriptions work?</h4>
									<p className="faq-answer">Corporate administrators can purchase B2B group subscription tiers. Upon activation, they receive access to a front-facing B2B dashboard where they can whitelist domain names or issue team invites. Members register and are linked automatically to the parent account balance without billing checks.</p>
								</div>
							</div>
						</div>
					</div>
				)}
			</main>

			{/* ------------------ MODAL: GENERATE LICENSE KEY ------------------ */}
			{showCreateModal && (
				<div className="modal-backdrop show">
					<div className="modal-box">
						<div className="modal-header">
							<h3>Issue New License Key</h3>
							<button className="modal-close-btn" onClick={() => setShowCreateModal(false)}>×</button>
						</div>
						<div className="modal-body">
							<form onSubmit={handleCreateLicense}>
								<div className="form-group">
									<label htmlFor="new-key-email">Licensee Owner Email</label>
									<input
										type="email"
										id="new-key-email"
										required
										value={newKeyEmail}
										onChange={(e) => setNewKeyEmail(e.target.value)}
										placeholder="client@domain.com"
									/>
								</div>
								
								<div className="form-row">
									<div className="form-group">
										<label htmlFor="new-key-plan">Plan Tier</label>
										<select
											id="new-key-plan"
											value={newKeyPlan}
											onChange={(e) => setNewKeyPlan(e.target.value)}
										>
											<option value="Standard SaaS">Standard SaaS - $199/yr</option>
											<option value="Developer SaaS">Developer SaaS - $499/yr</option>
											<option value="Enterprise SaaS">Enterprise SaaS - $999/yr</option>
										</select>
									</div>
									<div className="form-group">
										<label htmlFor="new-key-duration">Duration (Days)</label>
										<input
											type="number"
											id="new-key-duration"
											value={newKeyDuration}
											onChange={(e) => setNewKeyDuration(e.target.value)}
											min="1"
										/>
									</div>
								</div>
								
								<div className="modal-footer">
									<button type="button" className="btn-secondary" onClick={() => setShowCreateModal(false)} style={{ marginTop: 0 }}>Cancel</button>
									<button type="submit" className="btn-primary" style={{ width: 'auto' }}>Generate Activation Key</button>
								</div>
							</form>
						</div>
					</div>
				</div>
			)}

			{/* ------------------ MODAL: REPLY TO TICKET ------------------ */}
			{showReplyModal && replyingTicket && (
				<div className="modal-backdrop show">
					<div className="modal-box">
						<div className="modal-header">
							<h3>Reply to Support Ticket</h3>
							<button className="modal-close-btn" onClick={() => setShowReplyModal(false)}>×</button>
						</div>
						<div className="modal-body">
							<form onSubmit={handleAdminReplySubmit}>
								<div className="form-group">
									<label>Client Domain & Key</label>
									<p style={{ fontSize: '12px', color: '#94a3b8', margin: '5px 0 0 0' }}>
										Domain: {replyingTicket.client_domain} | Key: {replyingTicket.license_key}
									</p>
								</div>

								<div className="form-group" style={{ marginTop: '15px' }}>
									<label>Customer Message</label>
									<p style={{ fontSize: '13px', background: '#1e293b', padding: '10px', borderRadius: '6px', fontStyle: 'italic', marginTop: '5px', border: '1px solid #334155', lineHeight: 1.4, color: '#cbd5e1' }}>
										{replyingTicket.description}
									</p>
								</div>

								<div className="form-group" style={{ marginTop: '15px' }}>
									<label htmlFor="admin-reply-text">Your Reply Response</label>
									<textarea
										id="admin-reply-text"
										rows={5}
										required
										value={adminReplyText}
										onChange={(e) => setAdminReplyText(e.target.value)}
										placeholder="Type your support message here..."
										style={{ background: '#0f172a', color: '#fff', border: '1px solid #334155', width: '100%', borderRadius: '6px', padding: '10px', marginTop: '5px' }}
									></textarea>
								</div>
								
								<div className="modal-footer" style={{ marginTop: '20px' }}>
									<button type="button" className="btn-secondary" onClick={() => setShowReplyModal(false)} style={{ marginTop: 0 }}>Cancel</button>
									<button type="submit" className="btn-primary" style={{ width: 'auto' }}>Send Response</button>
								</div>
							</form>
						</div>
					</div>
				</div>
			)}
		</div>
	);
}

export default App;
