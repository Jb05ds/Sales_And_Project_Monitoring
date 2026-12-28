<script setup>
import axios from 'axios';
import { computed, onMounted, reactive, ref } from 'vue';
import {
  Chart as ChartJS, CategoryScale, LinearScale, BarElement, BarController,
  Title, Tooltip, Legend, LineElement, PointElement, LineController
} from 'chart.js';
import { Bar } from 'vue-chartjs';

ChartJS.register(CategoryScale, LinearScale, BarElement, BarController, Title, Tooltip, Legend, LineElement, PointElement, LineController);

axios.defaults.headers.common['X-CSRF-TOKEN'] = document.querySelector('meta[name="csrf-token"]')?.content;
axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

const user = ref(null);
const page = ref('dashboard');
const login = reactive({ email: '', password: '', remember: false });
const loginError = ref('');
const today = new Date();
const manilaDateParts = new Intl.DateTimeFormat('en-US', {
  timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit'
}).formatToParts(today);
const localToday = ref(
  `${manilaDateParts.find(part => part.type === 'year').value}-${manilaDateParts.find(part => part.type === 'month').value}-${manilaDateParts.find(part => part.type === 'day').value}`
);

const dashboard = ref({ total_sales: 0, sales_this_month: 0, late_projects: 0, target: 0, target_percent: 0 });
const targetForm = reactive({ month: localToday.value.slice(0, 7), target_amount: 1000000 });

const projects = ref([]);
const pagination = ref({});
const agents = ref([]);
const filters = reactive({ search: '', size: '', status: '', agent: '', from: '', to: '', sales_only: '' });
const selectedProject = ref(null);
const formOpen = ref(false);
const formError = ref('');
const editDatesAdjusted = ref(false);
const approvalProject = ref(null);
const approvalError = ref('');
const approvalDateAdjusted = ref(false);
const rejectionProject = ref(null);
const rejectionError = ref('');
const rejectionRemarks = ref('');
const approvalForm = reactive({ start_date: '', deadline: '' });
const form = reactive({
  id: null, name: '', client: '', description: '', price: '', status: 'Inquiry',
  start_date: '', deadline: '', progress: 0, agent_id: '', remarks: ''
});

const reportType = ref('sales');
const reportData = ref({ rows: [], total: 0 });
const reportDataType = ref('sales');
const reportFilters = reactive({ from: '', to: '', size: '', status: '', agent: '' });
const analyticsRange = reactive({ from: '', to: '' });
const analytics = ref({
  sales_by_month: {}, sales_by_size: {}, sales_by_agent: {}, projects_by_status: {},
  win_rate: 0, average_duration: {}, targets: [], agent_performance: []
});
let reportRequestSequence = 0;
let analyticsRequestSequence = 0;
let projectRequestSequence = 0;

const currency = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP', maximumFractionDigits: 0 });
const calendarDateFormatter = new Intl.DateTimeFormat('en-PH', { timeZone: 'UTC' });
const reportGeneratedOn = new Intl.DateTimeFormat('en-PH').format(new Date());
const reportTotalLabel = computed(() => ({
  sales: 'Total sales',
  status: 'Projects',
  late: 'Late projects',
  agent: 'Total sales across agents'
}[reportType.value]));
const statuses = ['Inquiry', 'For approval', 'Approved', 'Ongoing', 'Completed', 'Rejected'];
const submissionStatuses = ['Inquiry', 'For approval'];
const pendingApprovals = computed(() => dashboard.value.pending_approvals || []);
const pendingApprovalsCount = computed(() => dashboard.value.pending_approvals_count || 0);
const maxAgentSales = computed(() => Math.max(
  1,
  ...analytics.value.agent_performance.map(agent => Number(agent.total_sales) || 0)
));
const formSize = computed(() => {
  const price = Number(form.price);
  if (!price) return '-';
  if (price < 100000) return 'Small';
  if (price < 500000) return 'Medium';
  return 'Large';
});
const formDuration = computed(() => {
  if (!form.start_date || !form.deadline) return null;
  const start = Date.parse(`${form.start_date}T00:00:00Z`);
  const deadline = Date.parse(`${form.deadline}T00:00:00Z`);
  if (Number.isNaN(start) || Number.isNaN(deadline) || deadline < start) return null;
  return Math.floor((deadline - start) / 86400000) + 1;
});

function dateOnly(value) {
  return typeof value === 'string' ? value.slice(0, 10) : '';
}

function addCalendarDays(value, days) {
  const [year, month, day] = value.split('-').map(Number);
  return new Date(Date.UTC(year, month - 1, day + days)).toISOString().slice(0, 10);
}

function normalizeSchedule(start, deadline, notBefore) {
  const startDate = start && start >= notBefore ? start : notBefore;
  const daysToShift = start && start < startDate
    ? (Date.parse(`${startDate}T00:00:00Z`) - Date.parse(`${start}T00:00:00Z`)) / 86400000
    : 0;
  const shiftedDeadline = deadline && daysToShift ? addCalendarDays(deadline, daysToShift) : deadline;

  return {
    startDate,
    deadline: shiftedDeadline && shiftedDeadline < startDate ? startDate : shiftedDeadline || '',
    adjusted: Boolean(daysToShift || (deadline && deadline < startDate))
  };
}

async function doLogin() {
  loginError.value = '';
  try {
    const { data } = await axios.post('/api/login', login);
    axios.defaults.headers.common['X-CSRF-TOKEN'] = data.csrf_token;
    user.value = data.user;
    await loadAll();
  } catch (error) {
    loginError.value = error.response?.data?.message || 'Unable to sign in.';
  }
}

async function logout() {
  const { data } = await axios.post('/api/logout');
  axios.defaults.headers.common['X-CSRF-TOKEN'] = data.csrf_token;
  user.value = null;
}

async function loadAll() {
  await Promise.all([loadDashboard(), loadProjects(), loadReports(), loadAnalytics()]);
}

async function loadDashboard() {
  const { data } = await axios.get('/api/dashboard');
  dashboard.value = data;
  if (data.today) localToday.value = data.today;
  targetForm.target_amount = data.target || 1000000;
}

async function loadProjects(extra = {}) {
  const requestSequence = ++projectRequestSequence;
  const params = { ...filters, ...extra };
  const { data } = await axios.get('/api/projects', { params });
  if (requestSequence !== projectRequestSequence) return;
  projects.value = data.projects.data;
  pagination.value = data.projects;
  agents.value = data.agents;
}

async function showAllProjects() {
  Object.assign(filters, { search: '', size: '', status: '', agent: '', from: '', to: '', sales_only: '' });
  page.value = 'projects';
  await loadProjects();
}

async function loadApprovals() {
  Object.assign(filters, { search: '', size: '', status: 'For approval', agent: '', from: '', to: '', sales_only: '' });
  page.value = 'approvals';
  await loadProjects();
}

function openNewProject() {
  Object.assign(form, { id: null, name: '', client: '', description: '', price: '', status: 'Inquiry', start_date: '', deadline: '', progress: 0, agent_id: '', remarks: '' });
  formError.value = '';
  editDatesAdjusted.value = false;
  formOpen.value = true;
}

async function openProject(project) {
  const { data } = await axios.get(`/api/projects/${project.id}`);
  selectedProject.value = data.project;
}

function editProject(project) {
  selectedProject.value = null;
  let startDate = dateOnly(project.start_date);
  let deadline = dateOnly(project.deadline);
  const approvalDate = dateOnly(project.date_approved);
  editDatesAdjusted.value = Boolean(approvalDate && startDate && startDate < approvalDate);
  if (editDatesAdjusted.value) {
    const schedule = normalizeSchedule(startDate, deadline, approvalDate);
    startDate = schedule.startDate;
    deadline = schedule.deadline;
  }
  Object.assign(form, {
    id: project.id, name: project.name, client: project.client, description: project.description,
    price: project.price, status: project.status, start_date: startDate,
    deadline, progress: project.progress,
    agent_id: project.agent_id, remarks: project.remarks || ''
  });
  formError.value = '';
  formOpen.value = true;
}

async function saveProject() {
  formError.value = '';
  try {
    const payload = { ...form };
    if (user.value.role !== 'manager') delete payload.agent_id;
    if (!['Approved', 'Ongoing', 'Completed'].includes(form.status)) delete payload.progress;
    if (form.id) await axios.put(`/api/projects/${form.id}`, payload);
    else await axios.post('/api/projects', payload);
    formOpen.value = false;
    await Promise.all([loadProjects(), loadDashboard(), loadReports(), loadAnalytics()]);
  } catch (error) {
    formError.value = error.response?.data?.message || Object.values(error.response?.data?.errors || {})[0]?.[0] || 'Unable to save project.';
  }
}

async function approveProject(project) {
  approvalProject.value = project;
  approvalError.value = '';
  const proposedStart = dateOnly(project.start_date);
  const proposedDeadline = dateOnly(project.deadline);
  const schedule = normalizeSchedule(proposedStart, proposedDeadline, localToday.value);
  approvalForm.start_date = schedule.startDate;
  approvalForm.deadline = schedule.deadline;
  approvalDateAdjusted.value = schedule.adjusted;
}

async function saveApproval() {
  try {
    await axios.post(`/api/projects/${approvalProject.value.id}/approve`, approvalForm);
    approvalProject.value = null;
    selectedProject.value = null;
    await loadAll();
  } catch (error) {
    approvalError.value = error.response?.data?.message
      || Object.values(error.response?.data?.errors || {})[0]?.[0]
      || 'Unable to approve project.';
  }
}

async function rejectProject(project) {
  rejectionProject.value = project;
  rejectionRemarks.value = '';
  rejectionError.value = '';
}

async function saveRejection() {
  try {
    await axios.post(`/api/projects/${rejectionProject.value.id}/reject`, {
      remarks: rejectionRemarks.value
    });
    rejectionProject.value = null;
    selectedProject.value = null;
    await loadAll();
  } catch (error) {
    rejectionError.value = error.response?.data?.message
      || Object.values(error.response?.data?.errors || {})[0]?.[0]
      || 'Unable to reject project.';
  }
}

async function saveTarget() {
  await axios.put('/api/monthly-target', targetForm);
  await loadDashboard();
}

async function loadReports() {
  const requestSequence = ++reportRequestSequence;
  const type = reportType.value;
  if (type !== reportDataType.value) reportData.value = { rows: [], total: 0 };
  const { data } = await axios.get('/api/reports', { params: { type, ...reportFilters } });
  if (requestSequence === reportRequestSequence) {
    reportData.value = data;
    reportDataType.value = type;
  }
}

function exportReport(format) {
  const params = new URLSearchParams({ type: reportType.value, format, ...reportFilters });
  window.location.href = `/api/reports/export?${params}`;
}

async function loadAnalytics() {
  const requestSequence = ++analyticsRequestSequence;
  const [analyticsResponse, agentsResponse] = await Promise.all([
    axios.get('/api/analytics', { params: analyticsRange }),
    axios.get('/api/reports', { params: { type: 'agent', ...analyticsRange } })
  ]);
  if (requestSequence === analyticsRequestSequence) {
    analytics.value = { ...analyticsResponse.data, agent_performance: agentsResponse.data.rows };
  }
}

function chartData(obj, label, color = '#0878dd') {
  return {
    labels: Object.keys(obj || {}),
    datasets: [{ label, data: Object.values(obj || {}), backgroundColor: color, borderRadius: 6, maxBarThickness: 52 }]
  };
}

function salesMonthChart() {
  const sales = analytics.value.sales_by_month || {};
  const targets = analytics.value.targets || [];
  const monthLabels = Array.from(new Set([
    ...Object.keys(sales),
    ...targets.map(t => t.month)
  ])).sort();
  return {
    labels: monthLabels,
    datasets: [
      { label: 'Sales', data: monthLabels.map(month => sales[month] || 0), backgroundColor: '#0878dd', borderRadius: 6, maxBarThickness: 52 },
      { type: 'line', label: 'Target', data: monthLabels.map(month => targets.find(t => t.month === month)?.target_amount || 0), borderColor: '#f08a5d', backgroundColor: '#f08a5d', tension: 0.2, pointRadius: 4 }
    ]
  };
}

function onMonthlyChartClick(event, _elements, chart) {
  const points = chart.getElementsAtEventForMode(event, 'nearest', { intersect: true }, true);
  if (!points.length || points[0].datasetIndex !== 0) return;
  const month = chart.data.labels[points[0].index];
  analyticsClick('month', event, chart, month);
}

const barOptions = {
  responsive: true,
  maintainAspectRatio: false,
  plugins: {
    legend: { display: false, labels: { font: { family: 'Poppins', size: 11 } } },
    tooltip: { titleFont: { family: 'Poppins' }, bodyFont: { family: 'Poppins' } }
  },
  scales: {
    x: {
      grid: { display: false },
      ticks: { color: '#5f7588', font: { family: 'Poppins', size: 10 } }
    },
    y: {
      beginAtZero: true,
      border: { display: false },
      grid: { color: '#edf2f6' },
      ticks: { color: '#6f8293', font: { family: 'Poppins', size: 10 } }
    }
  }
};
function printReport() {
  window.print();
}

async function openAgentSales(agentId) {
  Object.assign(filters, {
    search: '',
    size: '',
    status: '',
    agent: agentId,
    from: analyticsRange.from,
    to: analyticsRange.to,
    sales_only: 1
  });
  page.value = 'projects';
  await loadProjects();
}

async function analyticsClick(type, event, chart, selectedLabel = null) {
  const points = chart.getElementsAtEventForMode(event, 'nearest', { intersect: true }, true);
  if (!points.length && !selectedLabel) return;
  const label = selectedLabel || chart.data.labels[points[0].index];
  Object.assign(filters, {
    search: '',
    size: '',
    status: '',
    agent: '',
    from: analyticsRange.from,
    to: analyticsRange.to,
    sales_only: ''
  });
  if (type === 'size') filters.size = label;
  if (type === 'status') filters.status = label;
  if (type === 'size' || type === 'agent' || type === 'month' || type === 'duration') filters.sales_only = 1;
  if (type === 'duration') {
    filters.size = label;
    filters.sales_only = 1;
  }
  if (type === 'month') {
    const [year, month] = label.split('-').map(Number);
    filters.from = `${label}-01`;
    filters.to = `${label}-${String(new Date(year, month, 0).getDate()).padStart(2, '0')}`;
  }
  if (type === 'agent') {
    const match = agents.value.find(a => a.name === label);
    if (match) filters.agent = match.id;
  }
  page.value = 'projects';
  await loadProjects();
}

function formatDate(value) {
  const match = typeof value === 'string' && value.match(/^(\d{4})-(\d{2})-(\d{2})/);
  if (!match) return '-';

  const [, year, month, day] = match;
  const calendarDate = new Date(Date.UTC(Number(year), Number(month) - 1, Number(day)));

  return calendarDateFormatter.format(calendarDate);
}

onMounted(async () => {
  try {
    const { data } = await axios.get('/api/user');
    user.value = data.user;
    await loadAll();
  } catch {
    user.value = null;
  }
});
</script>

<template>
  <main v-if="!user" class="login-shell">
    <section class="login-card">
      <div class="brand-mark">SP</div>
      <p class="eyebrow">Sales Operations</p>
      <h1>Project monitoring</h1>
      <p class="muted">Sign in to manage projects and sales performance.</p>
      <form @submit.prevent="doLogin">
        <label>Email address<input v-model="login.email" type="email" required placeholder="name@company.com"></label>
        <label>Password<input v-model="login.password" type="password" required placeholder="Password"></label>
        <label class="check"><input v-model="login.remember" type="checkbox"> Remember me</label>
        <p v-if="loginError" class="error">{{ loginError }}</p>
        <button class="primary" type="submit">Sign in</button>
      </form>
    </section>
  </main>

  <div v-else class="app-shell">
    <aside class="sidebar">
      <div class="brand"><span class="brand-mark">SP</span><span>Sales Monitor</span></div>
      <nav :class="{ 'manager-nav': user.role === 'manager' }">
        <button :class="{ active: page === 'dashboard' }" @click="page = 'dashboard'">Dashboard</button>
        <button :class="{ active: page === 'projects' }" @click="showAllProjects">Projects</button>
        <button v-if="user.role === 'manager'" :class="{ active: page === 'approvals' }" @click="loadApprovals">Approvals <span v-if="pendingApprovalsCount" class="nav-count">{{ pendingApprovalsCount }}</span></button>
        <button :class="{ active: page === 'reports' }" @click="page = 'reports'; loadReports()">Reports</button>
        <button :class="{ active: page === 'analytics' }" @click="page = 'analytics'; loadAnalytics()">Analytics</button>
      </nav>
      <div class="user-card">
        <div class="avatar">{{ user.name.charAt(0) }}</div>
        <div><strong>{{ user.name }}</strong><small>{{ user.role }}</small></div>
        <button class="icon-button" title="Sign out" @click="logout">↗</button>
      </div>
    </aside>

    <section class="content">
      <header class="topbar">
        <div><p class="eyebrow">WORKSPACE</p><h1>{{ page[0].toUpperCase() + page.slice(1) }}</h1></div>
        <button v-if="['projects','approvals'].includes(page)" class="primary" @click="openNewProject">+ Add project</button>
      </header>

      <section v-if="page === 'dashboard'" class="page">
        <div class="metrics">
          <article><span>Total sales</span><strong>{{ currency.format(dashboard.total_sales) }}</strong><small>Approved, ongoing, and completed</small></article>
          <article><span>Sales this month</span><strong>{{ currency.format(dashboard.sales_this_month) }}</strong><small>{{ dashboard.target_percent }}% of target</small></article>
          <article><span>Late projects</span><strong>{{ dashboard.late_projects }}</strong><small>Deadline passed</small></article>
        </div>
        <div class="grid-two">
          <article class="panel">
            <div class="panel-title"><div><p class="eyebrow">MONTHLY GOAL</p><h2>Target progress</h2></div></div>
            <div class="progress-ring">
              <div class="progress-copy"><strong>{{ dashboard.target_percent }}%</strong><span>of {{ currency.format(dashboard.target) }}</span></div>
              <div class="ring" :style="{ '--progress': `${Math.min(dashboard.target_percent, 100)}%` }"></div>
            </div>
          </article>
          <article v-if="user.role === 'manager'" class="panel">
            <div class="panel-title"><div><p class="eyebrow">SET TARGET</p><h2>Monthly sales target</h2></div></div>
            <form class="inline-form" @submit.prevent="saveTarget">
              <label>Month<input v-model="targetForm.month" type="month" required></label>
              <label>Target amount<input v-model="targetForm.target_amount" type="number" min="0" step="1000" required></label>
              <button class="primary" type="submit">Save target</button>
            </form>
          </article>
        </div>
        <article v-if="user.role === 'manager'" class="panel approvals-panel">
          <div class="panel-title">
            <div><p class="eyebrow">MANAGER ACTIONS</p><h2>Awaiting approval</h2></div>
            <button class="secondary" @click="loadApprovals">View approval queue</button>
          </div>
          <div v-if="pendingApprovals.length" class="approval-list">
            <div v-for="project in pendingApprovals" :key="project.id" class="approval-row">
              <button class="approval-project" @click="openProject(project)">
                <strong>{{ project.name }}</strong>
                <span>{{ project.client }} · {{ project.agent?.name }} · {{ currency.format(project.price) }}</span>
              </button>
              <div class="approval-actions">
                <button class="secondary" @click="rejectProject(project)">Reject</button>
                <button class="primary" @click="approveProject(project)">Approve</button>
              </div>
            </div>
          </div>
          <p v-else class="empty-state">No projects are waiting for approval.</p>
        </article>
      </section>

      <section v-if="page === 'projects'" class="page">
        <div v-if="filters.sales_only" class="sales-filter-notice">
          Showing approved, ongoing, and completed sales behind this chart
          <span v-if="filters.from || filters.to">from {{ filters.from || 'any date' }} to {{ filters.to || 'any date' }}</span>.
          <button @click="showAllProjects">Clear</button>
        </div>
        <div class="project-list-meta">
          Showing {{ pagination.from || 0 }}–{{ pagination.to || 0 }} of {{ pagination.total || 0 }} projects
        </div>
        <div class="filters">
          <input v-model="filters.search" placeholder="Search project or client" @input="loadProjects()">
          <input v-model="filters.from" type="date" aria-label="From date" @change="loadProjects()">
          <input v-model="filters.to" type="date" aria-label="To date" @change="loadProjects()">
          <select v-model="filters.size" @change="loadProjects()"><option value="">All sizes</option><option>Small</option><option>Medium</option><option>Large</option></select>
          <select v-model="filters.status" @change="loadProjects()"><option value="">All statuses</option><option v-for="s in statuses" :key="s">{{ s }}</option></select>
          <select v-if="user.role === 'manager'" v-model="filters.agent" @change="loadProjects()"><option value="">All agents</option><option v-for="a in agents" :key="a.id" :value="a.id">{{ a.name }}</option></select>
        </div>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Project</th><th>Size</th><th>Status</th><th>Duration</th><th>Deadline</th><th>Agent</th><th>Progress</th></tr></thead>
            <tbody>
              <tr v-for="project in projects" :key="project.id" :class="{ late: project.is_late }" @click="openProject(project)">
                <td><strong>{{ project.name }}</strong><small>{{ project.client }}</small></td>
                <td><span class="tag">{{ project.size }}</span></td>
                <td><span :class="['status', project.status.toLowerCase().replace(' ', '-')]">{{ project.status }}</span></td>
                <td>{{ project.duration ? `${project.duration} days` : '-' }}</td>
                <td>{{ formatDate(project.deadline) }}<small v-if="project.is_late" class="late-label">Late</small></td>
                <td>{{ project.agent?.name }}</td>
                <td>
                  <button
                    v-if="['Approved','Ongoing','Completed'].includes(project.status)"
                    class="progress-edit-button"
                    :aria-label="`Edit progress for ${project.name}`"
                    @click.stop="editProject(project)"
                  >
                    <span class="bar"><span :style="{ width: project.progress + '%' }"></span></span>
                    <strong>{{ project.progress }}%</strong>
                    <small>Edit progress</small>
                  </button>
                  <span v-else class="progress-readonly">{{ project.progress }}%</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-if="pagination.last_page > 1" class="pagination">
          <button class="secondary" :disabled="pagination.current_page <= 1" @click="loadProjects({ page: pagination.current_page - 1 })">Previous</button>
          <span>Page {{ pagination.current_page }} of {{ pagination.last_page }}</span>
          <button class="secondary" :disabled="pagination.current_page >= pagination.last_page" @click="loadProjects({ page: pagination.current_page + 1 })">Next</button>
        </div>
      </section>

      <section v-if="page === 'approvals'" class="page">
        <div class="queue-heading">
          <div>
            <p class="eyebrow">MANAGER WORKFLOW</p>
            <h2>Review submitted proposals</h2>
            <p class="muted">Approve to record the approval date and start work, or reject with a required reason.</p>
          </div>
          <span class="queue-count">{{ pagination.total || 0 }} waiting</span>
        </div>
        <div v-if="projects.length" class="approval-queue">
          <article v-for="project in projects" :key="project.id" class="approval-card">
            <div class="approval-card-head">
              <button class="approval-project" @click="openProject(project)">
                <strong>{{ project.name }}</strong>
                <span>{{ project.client }} · {{ project.agent?.name }}</span>
              </button>
              <span class="tag">{{ project.size }}</span>
            </div>
            <p>{{ project.description }}</p>
            <div class="approval-card-foot">
              <strong>{{ currency.format(project.price) }}</strong>
              <div class="approval-actions">
                <button class="secondary" @click="rejectProject(project)">Reject</button>
                <button class="primary" @click="approveProject(project)">Approve</button>
              </div>
            </div>
          </article>
        </div>
        <article v-else class="panel empty-queue">
          <span class="empty-queue-icon">✓</span>
          <h2>You're all caught up</h2>
          <p>No projects are waiting for approval.</p>
        </article>
        <div v-if="pagination.last_page > 1" class="pagination">
          <button class="secondary" :disabled="pagination.current_page <= 1" @click="loadProjects({ page: pagination.current_page - 1 })">Previous</button>
          <span>Page {{ pagination.current_page }} of {{ pagination.last_page }}</span>
          <button class="secondary" :disabled="pagination.current_page >= pagination.last_page" @click="loadProjects({ page: pagination.current_page + 1 })">Next</button>
        </div>
      </section>

      <section v-if="page === 'reports'" class="page">
        <div class="report-tabs">
          <button v-for="t in ['sales','status','late','agent']" :key="t" :class="{ active: reportType === t }" @click="reportType=t; loadReports()">{{ t === 'sales' ? 'Sales report' : t === 'status' ? 'Project status' : t === 'late' ? 'Late projects' : 'Agent report' }}</button>
        </div>
        <div class="filters">
          <input v-model="reportFilters.from" type="date" @change="loadReports()">
          <input v-model="reportFilters.to" type="date" @change="loadReports()">
          <select v-model="reportFilters.size" @change="loadReports()"><option value="">All sizes</option><option>Small</option><option>Medium</option><option>Large</option></select>
          <select v-model="reportFilters.status" @change="loadReports()"><option value="">All statuses</option><option v-for="s in statuses" :key="s">{{ s }}</option></select>
          <select v-if="user.role === 'manager'" v-model="reportFilters.agent" @change="loadReports()"><option value="">All agents</option><option v-for="a in agents" :key="a.id" :value="a.id">{{ a.name }}</option></select>
        </div>
        <div class="report-export-toolbar">
          <div>
            <strong>Export the filtered report</strong>
            <small>Exports use the date, size, status, and agent filters above.</small>
          </div>
          <div class="report-export-actions">
            <button class="secondary" @click="printReport">Export PDF</button>
            <button class="primary" @click="exportReport('xlsx')">Download Excel (.xlsx)</button>
          </div>
        </div>
        <div id="report-print-area" class="panel report-panel">
          <div class="print-only">
            <p class="eyebrow">SALES &amp; PROJECT MONITOR</p>
            <h1>{{ reportType === 'agent' ? 'Agent performance report' : `${reportType} report` }}</h1>
            <p>Generated {{ reportGeneratedOn }} · Filters are reflected in this report.</p>
          </div>
          <div class="panel-title">
            <div><p class="eyebrow">{{ reportType }} report</p><h2>{{ reportType === 'agent' ? 'Agent performance' : 'Project records' }}</h2></div>
            <div class="report-total"><small>{{ reportTotalLabel }}</small><strong>{{ ['sales', 'agent'].includes(reportType) ? currency.format(reportData.total) : reportData.total }}</strong></div>
          </div>
          <table v-if="reportType === 'agent'">
            <thead><tr><th>Agent</th><th>Sales</th><th>Total sales</th><th>Win rate</th><th>Late</th></tr></thead>
            <tbody><tr v-for="row in reportData.rows" :key="row.agent"><td>{{ row.agent }}</td><td>{{ row.sales_count }}</td><td>{{ currency.format(row.total_sales) }}</td><td>{{ row.win_rate }}%</td><td>{{ row.late_projects }}</td></tr></tbody>
          </table>
          <table v-else-if="reportType === 'sales'">
            <thead><tr><th>Project</th><th>Client</th><th>Size</th><th>Price</th><th>Date approved</th><th>Agent</th></tr></thead>
            <tbody><tr v-for="row in reportData.rows" :key="row.id"><td>{{ row.name }}</td><td>{{ row.client }}</td><td>{{ row.size }}</td><td>{{ currency.format(row.price) }}</td><td>{{ formatDate(row.date_approved) }}</td><td>{{ row.agent?.name }}</td></tr></tbody>
          </table>
          <table v-else-if="reportType === 'late'">
            <thead><tr><th>Project</th><th>Deadline</th><th>Days late</th><th>% complete</th><th>Agent</th></tr></thead>
            <tbody><tr v-for="row in reportData.rows" :key="row.id"><td>{{ row.name }}</td><td>{{ formatDate(row.deadline) }}</td><td>{{ row.days_late }}</td><td>{{ row.progress }}%</td><td>{{ row.agent?.name }}</td></tr></tbody>
          </table>
          <table v-else>
            <thead><tr><th>Project</th><th>Status</th><th>% complete</th><th>Start date</th><th>Deadline</th><th>Duration</th></tr></thead>
            <tbody><tr v-for="row in reportData.rows" :key="row.id"><td>{{ row.name }}</td><td>{{ row.status }}</td><td>{{ row.progress }}%</td><td>{{ formatDate(row.start_date) }}</td><td>{{ formatDate(row.deadline) }}</td><td>{{ row.duration ? `${row.duration} days` : '-' }}</td></tr></tbody>
          </table>
        </div>
      </section>

      <section v-if="page === 'analytics'" class="page">
        <div class="filters analytics-filter">
          <label>From<input v-model="analyticsRange.from" type="date" @change="loadAnalytics()"></label>
          <label>To<input v-model="analyticsRange.to" type="date" @change="loadAnalytics()"></label>
        </div>
        <div class="charts-grid">
          <article class="panel chart-card"><h2>Sales by month</h2><div class="chart"><Bar :data="salesMonthChart()" :options="{...barOptions, plugins:{...barOptions.plugins,legend:{display:true}}, onClick:onMonthlyChartClick}"/></div></article>
          <article class="panel chart-card"><h2>Sales by project size</h2><div class="chart"><Bar :data="chartData(analytics.sales_by_size, 'Sales', '#f2a63b')" :options="{...barOptions, onClick: (e, _, chart) => analyticsClick('size', e, chart)}"/></div></article>
          <article class="panel chart-card agent-performance-card">
            <h2>Sales and agent performance</h2>
            <div v-if="analytics.agent_performance.length" class="agent-performance-list">
              <button
                v-for="agent in analytics.agent_performance"
                :key="agent.agent_id"
                class="agent-performance-row"
                :title="`Show ${agent.agent}'s approved projects`"
                @click="openAgentSales(agent.agent_id)"
              >
                <span class="agent-performance-heading">
                  <strong>{{ agent.agent }}</strong>
                  <b>{{ currency.format(agent.total_sales) }}</b>
                </span>
                <span class="agent-sales-track"><span :style="{ width: `${(agent.total_sales / maxAgentSales) * 100}%` }"></span></span>
                <span class="agent-performance-metrics">
                  <span>{{ agent.sales_count }} sales</span>
                  <span>{{ agent.win_rate }}% win rate</span>
                  <span :class="{ 'agent-late-count': agent.late_projects }">{{ agent.late_projects }} late</span>
                </span>
              </button>
            </div>
            <p v-else class="empty-state">No agent performance records in this date range.</p>
          </article>
          <article class="panel chart-card"><h2>Projects by status</h2><div class="chart"><Bar :data="chartData(analytics.projects_by_status, 'Projects', '#18a77a')" :options="{...barOptions, onClick: (e, _, chart) => analyticsClick('status', e, chart)}"/></div></article>
          <article class="panel chart-card win-card"><p class="eyebrow">WIN RATE</p><strong>{{ analytics.win_rate }}%</strong><small>Approved ÷ approved and rejected</small></article>
          <article class="panel chart-card"><h2>Average duration by size</h2><div class="chart"><Bar :data="chartData(analytics.average_duration, 'Days', '#6d89b4')" :options="{...barOptions, onClick: (e, _, chart) => analyticsClick('duration', e, chart)}"/></div></article>
        </div>
      </section>
    </section>

    <div v-if="formOpen" class="modal-backdrop" @click.self="formOpen=false">
      <section class="modal">
        <div class="modal-title"><div><p class="eyebrow">{{ form.id ? 'EDIT PROJECT' : 'NEW PROJECT' }}</p><h2>{{ form.id ? form.name : 'Project details' }}</h2></div><button class="icon-button" @click="formOpen=false">×</button></div>
        <form @submit.prevent="saveProject" class="project-form">
          <label>Project name<input v-model="form.name" required></label>
          <label>Client<input v-model="form.client" required></label>
          <label class="wide">Description<textarea v-model="form.description" required></textarea></label>
          <label>Price (₱)<input v-model="form.price" type="number" min="0.01" step="0.01" required></label>
          <label v-if="['Approved','Ongoing','Completed','Rejected'].includes(form.status)">Status<input :value="form.status + (form.status === 'Completed' ? ' · 100%' : '')" readonly></label>
          <label v-else>Status<select v-model="form.status"><option v-for="s in statuses" :key="s" :disabled="!submissionStatuses.includes(s)">{{ s }}</option></select></label>
          <label v-if="user.role === 'manager'">Assigned agent<select v-model="form.agent_id" :required="!form.id"><option value="">Select agent</option><option v-for="a in agents" :key="a.id" :value="a.id">{{ a.name }}</option></select></label>
          <label>Start date<input v-model="form.start_date" type="date" :disabled="['Approved','Ongoing','Completed'].includes(form.status)"></label>
          <label>Deadline<input v-model="form.deadline" type="date" :disabled="['Approved','Ongoing','Completed'].includes(form.status)"></label>
          <p v-if="editDatesAdjusted" class="date-adjustment-note wide">The saved start date was before approval. Saving this edit will align the schedule to the approval date.</p>
          <label v-if="['Approved','Ongoing','Completed'].includes(form.status)" class="wide progress-field">
            <span class="progress-field-heading"><span>% complete</span><strong>{{ form.progress }}%</strong></span>
            <input v-model.number="form.progress" type="range" min="0" max="100" step="1" aria-label="Project progress percentage">
            <small>Move the slider and save. Status updates automatically from progress.</small>
          </label>
          <div class="computed-fields wide">
            <div><span>Project size</span><strong>{{ formSize }}</strong><small>Computed from price</small></div>
            <div><span>Planned duration</span><strong>{{ formDuration ? `${formDuration} days` : 'Not set' }}</strong><small>Calendar days, inclusive</small></div>
            <div v-if="['Approved','Ongoing','Completed'].includes(form.status)"><span>Progress</span><strong>{{ form.progress }}%</strong><div class="bar"><span :style="{ width: `${form.progress}%` }"></span></div></div>
            <div v-else><span>Progress</span><strong>0%</strong><small>Available after approval</small></div>
          </div>
          <label class="wide">Remarks<textarea v-model="form.remarks"></textarea></label>
          <p v-if="formError" class="error wide">{{ formError }}</p>
          <div class="form-actions wide"><button type="button" class="secondary" @click="formOpen=false">Cancel</button><button class="primary" type="submit">Save project</button></div>
        </form>
      </section>
    </div>

    <div v-if="selectedProject" class="modal-backdrop" @click.self="selectedProject=null">
      <section class="modal details-modal">
        <div class="modal-title"><div><p class="eyebrow">{{ selectedProject.size }} project</p><h2>{{ selectedProject.name }}</h2></div><button class="icon-button" @click="selectedProject=null">×</button></div>
        <div class="detail-grid">
          <article><span>Client</span><strong>{{ selectedProject.client }}</strong></article>
          <article><span>Price</span><strong>{{ currency.format(selectedProject.price) }}</strong></article>
          <article><span>Status</span><strong>{{ selectedProject.status }}</strong></article>
          <article><span>Agent</span><strong>{{ selectedProject.agent?.name }}</strong></article>
          <article><span>Date approved</span><strong>{{ formatDate(selectedProject.date_approved) }}</strong></article>
          <article><span>Start date</span><strong>{{ formatDate(selectedProject.start_date) }}</strong></article>
          <article><span>Deadline</span><strong>{{ formatDate(selectedProject.deadline) }}</strong></article>
          <article><span>Duration</span><strong>{{ selectedProject.duration ? `${selectedProject.duration} days` : '-' }}</strong></article>
        </div>
        <p class="description">{{ selectedProject.description }}</p>
        <p v-if="selectedProject.remarks" class="project-remarks"><strong>Remarks:</strong> {{ selectedProject.remarks }}</p>
        <div class="progress-detail"><div><span>Progress</span><strong>{{ selectedProject.progress }}%</strong></div><div class="bar"><span :style="{ width: selectedProject.progress + '%' }"></span></div></div>
        <h3>History</h3>
        <div class="history"><div v-for="h in selectedProject.histories" :key="h.id"><span>{{ h.field }}</span><strong>{{ h.old_value || '-' }} → {{ h.new_value || '-' }}</strong><small>{{ h.user?.name }} · {{ formatDate(h.changed_at) }}</small></div></div>
        <div class="form-actions">
          <button v-if="user.role === 'manager' && selectedProject.status === 'For approval'" class="danger" @click="rejectProject(selectedProject)">Reject</button>
          <button v-if="user.role === 'manager' && selectedProject.status === 'For approval'" class="primary" @click="approveProject(selectedProject)">Approve</button>
          <button class="secondary" @click="editProject(selectedProject)">Edit project / progress</button>
        </div>
      </section>
    </div>

    <div v-if="approvalProject" class="modal-backdrop" @click.self="approvalProject=null">
      <section class="modal action-modal">
        <div class="modal-title">
          <div><p class="eyebrow">APPROVAL</p><h2>Approve {{ approvalProject.name }}</h2></div>
          <button class="icon-button" @click="approvalProject=null">×</button>
        </div>
        <p class="muted">Approval date will be recorded as today. Set the planned start date and deadline to begin work.</p>
        <p v-if="approvalDateAdjusted" class="date-adjustment-note">The proposed schedule was before today's business date. Dates were adjusted to keep approval valid.</p>
        <form class="action-form" @submit.prevent="saveApproval">
          <label>Start date<input v-model="approvalForm.start_date" type="date" :min="localToday" required></label>
          <label>Deadline<input v-model="approvalForm.deadline" type="date" :min="approvalForm.start_date || localToday" required></label>
          <p v-if="approvalError" class="error wide">{{ approvalError }}</p>
          <div class="form-actions wide">
            <button type="button" class="secondary" @click="approvalProject=null">Cancel</button>
            <button type="submit" class="primary">Confirm approval</button>
          </div>
        </form>
      </section>
    </div>

    <div v-if="rejectionProject" class="modal-backdrop" @click.self="rejectionProject=null">
      <section class="modal action-modal">
        <div class="modal-title">
          <div><p class="eyebrow">REJECTION</p><h2>Reject {{ rejectionProject.name }}</h2></div>
          <button class="icon-button" @click="rejectionProject=null">×</button>
        </div>
        <form class="action-form" @submit.prevent="saveRejection">
          <label class="wide">Reason for rejection<textarea v-model="rejectionRemarks" required rows="4" placeholder="Explain why this proposal was rejected"></textarea></label>
          <p v-if="rejectionError" class="error wide">{{ rejectionError }}</p>
          <div class="form-actions wide">
            <button type="button" class="secondary" @click="rejectionProject=null">Cancel</button>
            <button type="submit" class="danger">Confirm rejection</button>
          </div>
        </form>
      </section>
    </div>
  </div>
</template>
