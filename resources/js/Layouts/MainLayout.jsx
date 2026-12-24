import '../../css/layouts/main.css';
import { useState, useRef, useEffect } from 'react';
import { Link, usePage, router } from '@inertiajs/react';
import PageLoader from '@/Components/PageLoader';
import NotificationBell from '@/Components/NotificationBell';

export default function MainLayout({ children }) {
    const { auth } = usePage().props;
    const user  = auth?.user;
    const roles = user?.roles || [];

    const [dropdownOpen, setDropdownOpen] = useState(false);
    const dropdownRef = useRef(null);
    const [menuOpen, setMenuOpen] = useState(false);
    const navRef = useRef(null);

    const isAdmin     = roles.includes('super_admin') || roles.includes('sub_admin');
    const isCompany   = roles.includes('company');
    const isCandidate = roles.includes('candidate');

    function getInitials(name) {
        if (!name) return '?';
        return name.split(' ').map(n => n[0]).join('').toUpperCase().slice(0, 2);
    }

    function getAvatarBorderColor() {
        if (isAdmin)   return 'var(--coral)';
        if (isCompany) return 'var(--champagne)';
        return 'var(--cyan)';
    }

    useEffect(() => {
        function handleClickOutside(event) {
            if (dropdownRef.current && !dropdownRef.current.contains(event.target)) {
                setDropdownOpen(false);
            }
            if (!navRef.current?.contains(event.target)) setMenuOpen(false);
        }
        function handleEscape(event) {
            if (event.key === 'Escape') setMenuOpen(false);
        }
        document.addEventListener('mousedown', handleClickOutside);
        document.addEventListener('keydown', handleEscape);
        return () => {
            document.removeEventListener('mousedown', handleClickOutside);
            document.removeEventListener('keydown', handleEscape);
        };
    }, []);

    function getNavLinks() {
        if (isAdmin) {
            // Admin has the sidebar, but keep the top bar useful (not blank).
            return [
                { href: '/admin/dashboard', label: 'Dashboard' },
                { href: '/leaderboard',     label: 'Leaderboard' },
                { href: '/jobs',            label: 'Jobs' },
                { href: '/forum',           label: 'Forum' },
            ];
        }

        if (isCompany) {
            return [
                { href: '/forum',       label: 'Forum' },
                { href: '/leaderboard', label: 'Leaderboard' },
                { href: '/jobs',        label: 'Jobs' },
                { href: '/interviews',  label: 'Interviews' },
                { href: '/salaries',    label: 'Salaries' },
            ];
        }

        // Candidate + guest
        return [
            { href: '/forum',       label: 'Forum' },
            { href: '/leaderboard', label: 'Leaderboard' },
            { href: '/jobs',        label: 'Jobs' },
            { href: '/quiz',        label: 'Quizzes' },
            { href: '/challenges',  label: 'Challenges' },
            { href: '/interviews',  label: 'Interviews' },
            { href: '/salaries',    label: 'Salaries' },
        ];
    }

    function isActive(href) {
        const p = typeof window !== 'undefined' ? window.location.pathname : '';
        if (href === '/') return p === '/';
        return p.startsWith(href);
    }

    function handleLogout(e) {
        e.preventDefault();
        if (e.currentTarget.disabled) return;
        e.currentTarget.disabled = true;
        router.post('/logout');
    }

    return (
        <>
            <PageLoader />
            <nav ref={navRef} className={`navbar${isAdmin ? ' navbar--admin' : ''}`}>
                <div className="navbar-inner">

                    {/* Logo — signed-in users land on their dashboard, guests on home */}
                    <Link href={user ? '/dashboard' : '/'} className="nav-logo">
                        <span className="nav-logo-mark">DR</span>
                        <span className="nav-logo-text">Dev<span>Rank</span></span>
                    </Link>

                    {/* Nav Links (on a phone: a panel opened by the menu button) */}
                    <div id="nav-links" className={`nav-links${menuOpen ? ' open' : ''}`}>
                        {getNavLinks().map(link => (
                            <Link
                                key={link.href}
                                href={link.href}
                                className={`nav-link ${isActive(link.href) ? 'active' : ''}`}
                                onClick={() => setMenuOpen(false)}
                            >
                                {link.label}
                            </Link>
                        ))}
                    </div>

                    {/* Right Actions */}
                    <div className="nav-actions">
                        {user ? (
                            <>
                                {isAdmin && (
                                    <span className="nav-admin-badge">🔴 Admin Mode</span>
                                )}
                                {isCompany && user.company_name && (
                                    <span className="nav-company-name">{user.company_name}</span>
                                )}

                                <NotificationBell />

                                <div style={{ position: 'relative' }} ref={dropdownRef}>
                                    <div
                                        className="nav-user-pill"
                                        onClick={() => setDropdownOpen(o => !o)}
                                    >
                                        <div className="nav-avatar" style={{ borderColor: getAvatarBorderColor() }}>
                                            {getInitials(isCompany ? user.company_name : user.name)}
                                        </div>
                                        <span className="nav-user-name">
                                            {isAdmin
                                                ? (roles.includes('super_admin') ? 'Super Admin' : 'Sub Admin')
                                                : user.name}
                                        </span>
                                        <span className={`nav-caret${dropdownOpen ? ' open' : ''}`} aria-hidden="true">▾</span>
                                    </div>

                                    {dropdownOpen && (
                                        <div className="nav-dropdown">
                                            <Link href="/dashboard" className="nav-dropdown-item"
                                                onClick={() => setDropdownOpen(false)}>
                                                📊 Dashboard
                                            </Link>

                                            {isCompany && (
                                                <Link href="/company/profile" className="nav-dropdown-item"
                                                    onClick={() => setDropdownOpen(false)}>
                                                    🏢 Company Profile
                                                </Link>
                                            )}

                                            {isCompany && (
                                                <Link href="/company/interests" className="nav-dropdown-item"
                                                    onClick={() => setDropdownOpen(false)}>
                                                    💌 Sent Interests
                                                </Link>
                                            )}

                                            {isCandidate && (
                                                <Link href={`/candidate/${user.id}`} className="nav-dropdown-item"
                                                    onClick={() => setDropdownOpen(false)}>
                                                    👤 My Profile
                                                </Link>
                                            )}

                                            {isCandidate && (
                                                <Link href="/candidate/profile" className="nav-dropdown-item"
                                                    onClick={() => setDropdownOpen(false)}>
                                                    ✏️ Edit Profile
                                                </Link>
                                            )}

                                            {isCandidate && (
                                                <Link href="/my-applications" className="nav-dropdown-item"
                                                    onClick={() => setDropdownOpen(false)}>
                                                    📄 My Applications
                                                </Link>
                                            )}

                                            {isCandidate && (
                                                <Link href="/saved-jobs" className="nav-dropdown-item"
                                                    onClick={() => setDropdownOpen(false)}>
                                                    🔖 Saved Jobs
                                                </Link>
                                            )}

                                            {isCandidate && (
                                                <Link href="/candidate/saved-searches" className="nav-dropdown-item"
                                                    onClick={() => setDropdownOpen(false)}>
                                                    🔔 Saved Searches
                                                </Link>
                                            )}

                                            {isCandidate && (
                                                <Link href="/interests" className="nav-dropdown-item"
                                                    onClick={() => setDropdownOpen(false)}>
                                                    💌 Interests
                                                </Link>
                                            )}

                                            {isCandidate && (
                                                <Link href="/hires" className="nav-dropdown-item"
                                                    onClick={() => setDropdownOpen(false)}>
                                                    🎉 My Hires
                                                </Link>
                                            )}

                                            {isCandidate && (
                                                <Link href="/skill-paths" className="nav-dropdown-item"
                                                    onClick={() => setDropdownOpen(false)}>
                                                    📈 Skill Paths
                                                </Link>
                                            )}

                                            {isCandidate && (
                                                <Link href="/mock-interview" className="nav-dropdown-item"
                                                    onClick={() => setDropdownOpen(false)}>
                                                    🎤 Mock Interview
                                                </Link>
                                            )}

                                            <Link href="/account/settings" className="nav-dropdown-item"
                                                onClick={() => setDropdownOpen(false)}>
                                                🔒 Account &amp; Privacy
                                            </Link>

                                            <hr className="nav-dropdown-divider" />

                                            <button onClick={handleLogout} className="nav-dropdown-item"
                                                style={{ color: 'var(--coral)' }}>
                                                🚪 Log Out
                                            </button>
                                        </div>
                                    )}
                                </div>
                            </>
                        ) : (
                            <>
                                <Link href="/account" className="nav-btn-outline">Log In</Link>
                                <Link href="/account" className="nav-btn-primary">Get Started</Link>
                            </>
                        )}
                        <button type="button" className="nav-menu-btn" aria-label="Menu" aria-expanded={menuOpen} aria-controls="nav-links"
                            onClick={() => { setDropdownOpen(false); setMenuOpen(o => !o); }}>
                            {menuOpen ? '✕' : '☰'}
                        </button>
                    </div>
                </div>
            </nav>

            <div className="page-wrapper">
                {children}
            </div>
        </>
    );
}
