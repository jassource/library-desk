const API = 'api.php';

const $ = (s) => document.querySelector(s);
const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
}[c]));

if (sessionStorage.getItem('ld_auth') !== '1' || sessionStorage.getItem('ld_role') !== 'student') {
    window.location.href = 'index.html';
}

const uname = sessionStorage.getItem('ld_user') || 'Student';
$('#studentLabel').textContent = uname;
$('#studentAvatar').textContent = uname.slice(0, 1).toUpperCase() || 'S';

let studentBooks = [];

async function apiGet(action) {
    const res = await fetch(`${API}?action=${action}`);
    const data = await res.json();
    if (!data.success) throw new Error(data.message || 'Failed to load data.');
    return data.data;
}

function renderStudentBooks() {
    const q = $('#stuSearch').value.trim().toLowerCase();
    const st = $('#stuStatusFilter').value;

    const list = studentBooks.filter((b) =>
        (!q || String(b.book_name || '').toLowerCase().includes(q) || String(b.author || '').toLowerCase().includes(q)) &&
        (!st || b.status === st)
    );

    $('#studentBooksBody').innerHTML = list.map((b) => `
        <tr>
            <td>B${String(b.book_id).padStart(3, '0')}</td>
            <td>${esc(b.book_name)}</td>
            <td>${esc(b.author)}</td>
            <td>${esc(b.genre || '—')}</td>
            <td><span class="status ${String(b.status).toLowerCase() === 'issued' ? 'issued' : 'available'}">${esc(b.status)}</span></td>
        </tr>
    `).join('') || `<tr class="empty-row"><td colspan="5">No books found.</td></tr>`;
}

async function initStudent() {
    try {
        const [stats, books] = await Promise.all([apiGet('stats'), apiGet('books')]);
        $('#stuAvailableBooks').textContent = stats.available_books ?? 0;
        $('#stuTotalBooks').textContent = stats.total_books ?? 0;
        $('#stuIssuedBooks').textContent = stats.issued_books ?? 0;
        $('#stuAvailableCopies').textContent = stats.available_copies ?? 0;
        studentBooks = Array.isArray(books) ? books : [];
        renderStudentBooks();
    } catch (err) {
        $('#studentBooksBody').innerHTML = `<tr class="empty-row"><td colspan="5">${esc(err.message)}</td></tr>`;
    }
}

$('#stuSearch').addEventListener('input', renderStudentBooks);
$('#stuStatusFilter').addEventListener('change', renderStudentBooks);

$('#studentLogoutBtn').addEventListener('click', (e) => {
    e.preventDefault();
    sessionStorage.clear();
    window.location.href = 'index.html';
});

initStudent();
