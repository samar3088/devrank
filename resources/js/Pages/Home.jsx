import { Head, Link, usePage } from '@inertiajs/react';
import MainLayout from '@/Layouts/MainLayout';
import { FullFooter } from '@/Components/Footer';
import CountUp from '@/Components/CountUp';

const MEDALS = ['gold', 'silver', 'bronze'];
const initials = name => name.split(' ').map(n => n[0]).join('').toUpperCase().slice(0, 2);

export default function Home() {
    const { aiEnabled, stats, top } = usePage().props;

    return (
        <MainLayout>
            <Head title="Where Knowledge Builds Careers" />

            {/* ── Hero ──────────────────────────────────────── */}
            <section className="hero">
                <div className="hero-inner">
                    <div data-reveal-stagger="90">
                        <div className="hero-eyebrow" data-reveal="fade">🚀 The Future of Tech Hiring</div>
                        <h1 data-reveal>Your <em>Knowledge</em> Is Your Resume</h1>
                        <p className="hero-desc" data-reveal>
                            DevRank ranks developers by what they actually know — verified forum answers, skill quizzes, and real interview performance. Companies find the best talent. Candidates get fair, transparent hiring.
                        </p>
                        <div className="hero-cta" data-reveal>
                            <Link href="/account" className="btn-hero btn-hero-primary pop-on-active">Join as Candidate</Link>
                            <Link href="/account" className="btn-hero btn-hero-outline pop-on-active">Post Jobs as Company</Link>
                        </div>
                        <div className="hero-stats" data-reveal>
                            <div>
                                <div className="hero-stat-value"><CountUp end={stats.developers} /></div>
                                <div className="hero-stat-label">Ranked Developers</div>
                            </div>
                            <div>
                                <div className="hero-stat-value"><CountUp end={stats.hiring} /></div>
                                <div className="hero-stat-label">Companies Hiring</div>
                            </div>
                        </div>
                    </div>

                    {/* The current top developers */}
                    {top.length > 0 && (
                        <div className="hero-visual" data-reveal="scale">
                            <div className="hero-card-stack">
                                {top.slice(0, 3).map((dev, i) => (
                                    <Link key={dev.id} href={`/candidate/${dev.id}`} className={`hcard hcard-${i + 1}`}>
                                        <div className="hcard-rank-row" style={{ marginBottom: 0 }}>
                                            <div className={`rank-badge ${MEDALS[i]}`}>#{dev.rank}</div>
                                            <div className="home-avatar">{initials(dev.name)}</div>
                                            <div>
                                                <div className="hcard-name">{dev.name}</div>
                                                <div className="hcard-tag">{dev.score.toLocaleString('en-IN')} points</div>
                                            </div>
                                        </div>
                                    </Link>
                                ))}
                            </div>
                        </div>
                    )}
                </div>
            </section>

            {/* ── How It Works ───────────────────────────────── */}
            <section className="home-section">
                <div className="home-container">
                    <div className="section-header" data-reveal>
                        <span className="section-eyebrow">How It Works</span>
                        <h2>Hiring That Actually Makes Sense</h2>
                        <p>Three roles. One transparent platform. Zero ghosting.</p>
                    </div>

                    <div className="how-grid" data-reveal-stagger="110">
                        <div className="how-item hover-lift" data-reveal>
                            <div className="how-number">01</div>
                            <h3>Candidates Build Real Rank</h3>
                            <p>Answer forum questions, pass skill quizzes, share interview experiences. Each one adds to a rank score anyone can check.</p>
                        </div>
                        <div className="how-item hover-lift" data-reveal>
                            <div className="how-number">02</div>
                            <h3>Companies Find Verified Talent</h3>
                            <p>Browse ranked candidates by technology tag. Send direct outreach to top developers — without posting a job first.</p>
                        </div>
                        <div className="how-item hover-lift" data-reveal>
                            <div className="how-number">03</div>
                            <h3>Transparent Outcomes For All</h3>
                            <p>Mandatory rejection reasons. Interview experience reviews. Company trust scores. Everyone knows where they stand and why.</p>
                        </div>
                    </div>
                </div>
            </section>

            {/* ── Leaderboard Preview ────────────────────────── */}
            {top.length > 0 && (
                <section className="home-section" style={{paddingTop:0}}>
                    <div className="home-container">
                        <div style={{display:'flex',justifyContent:'space-between',alignItems:'center',marginBottom:'32px',flexWrap:'wrap',gap:'16px'}} data-reveal>
                            <div>
                                <span className="section-eyebrow" style={{marginBottom:'8px',display:'inline-flex',alignItems:'center',gap:'7px'}}><span className="dr-live-dot"></span> Live Rankings</span>
                                <h2 style={{fontSize:'clamp(1.8rem, 3vw, 2.2rem)',fontWeight:700,letterSpacing:'-0.03em'}}>Top Ranked Developers</h2>
                            </div>
                            <Link href="/leaderboard" className="btn-hero btn-hero-outline hover-raise" style={{padding:'9px 20px',fontSize:'14px'}}>View Full Leaderboard →</Link>
                        </div>

                        <div className="lb-preview" data-reveal="fade" data-reveal-stagger="60">
                            <div className="lb-row" style={{background:'var(--surface)',borderBottom:'1px solid var(--border2)'}} data-reveal="fade">
                                {['Rank', 'Candidate', ...(aiEnabled ? ['Human Score'] : []), 'Score'].map(heading => (
                                    <span key={heading} style={{fontSize:'12px',color:'var(--text3)',fontWeight:700,textTransform:'uppercase'}}>{heading}</span>
                                ))}
                            </div>
                            {top.map(dev => <LeaderboardRow key={dev.id} dev={dev} rank={dev.rank} aiEnabled={aiEnabled} />)}
                        </div>
                    </div>
                </section>
            )}

            {/* ── Company Trust System ────────────────────────── */}
            <section className="home-section">
                <div className="home-container">
                    <div data-reveal>
                        <span className="trust-eyebrow">Company Trust System</span>
                        <h2 style={{fontSize:'clamp(1.8rem, 3vw, 2.2rem)',fontWeight:700,letterSpacing:'-0.03em',marginBottom:'16px'}}>Companies Earn Their Reputation Too</h2>
                        <p style={{color:'var(--text2)',fontSize:'16px',lineHeight:'1.7',marginBottom:'28px'}}>Every company gets a transparent Trust Score based on how they treat candidates: whether they ghost people after interviews, and whether they answer applicants in time.</p>
                        <div className="badge-showcase" data-reveal-stagger="70">
                            <div className="badge-card hover-sheen hover-raise" data-reveal="scale">🏅 Transparent Employer</div>
                            <div className="badge-card hover-sheen hover-raise" data-reveal="scale">⚡ Fast Responder</div>
                            <div className="badge-card hover-sheen hover-raise" data-reveal="scale">✅ Trusted Hirer</div>
                            <div className="badge-card hover-sheen hover-raise" data-reveal="scale">❤️ Candidate Friendly</div>
                        </div>
                        <p style={{marginTop:'20px',fontSize:'13px',color:'var(--text3)'}}>Badges auto-awarded based on real platform data. Cannot be bought.</p>
                    </div>
                </div>
            </section>

            {/* ── CTA Banner ──────────────────────────────────── */}
            <section className="home-section-sm">
                <div className="home-container">
                    <div className="cta-banner hover-sheen" data-reveal="scale">
                        <span className="section-eyebrow" style={{marginBottom:'16px'}}>Start Today — Free</span>
                        <h2>Ready to Build Your Real Rank?</h2>
                        <p>Join developers who are getting hired based on what they know, not just what's on their CV.</p>
                        <div className="cta-buttons">
                            <Link href="/account" className="btn-hero btn-hero-primary pop-on-active">Join as Developer</Link>
                            <Link href="/account" className="btn-hero btn-hero-outline pop-on-active">Hire on DevRank</Link>
                        </div>
                    </div>
                </div>
            </section>

            <FullFooter />
        </MainLayout>
    );
}

function LeaderboardRow({ dev, rank, aiEnabled }) {
    return (
        <Link href={`/candidate/${dev.id}`} className="lb-row" data-reveal="fade">
            <div className={`rank-badge ${MEDALS[rank - 1] ?? ''}`}>#{rank}</div>
            <div style={{display:'flex',alignItems:'center',gap:'10px'}}>
                <div className="home-avatar">{initials(dev.name)}</div>
                <div>
                    <div style={{fontWeight:600,fontSize:'14px'}}>{dev.name}</div>
                    {dev.location && <div style={{fontSize:'12px',color:'var(--text3)'}}>{dev.location}</div>}
                </div>
            </div>
            {aiEnabled && (
                <div className="human-score">
                    <div className="hs-bar"><div className="hs-fill bar-grow" data-reveal="none" style={{'--bar-w':`${dev.human_score}%`}}></div></div>
                    {Math.round(dev.human_score)}%
                </div>
            )}
            <div className="lb-score">{dev.score.toLocaleString('en-IN')}</div>
        </Link>
    );
}
