<?php
// AIraut public homepage. The existing authentication and portal pages remain separate.
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#f8f6ef">
  <title>AIraut — Learning for Life</title>
  <meta name="description" content="AIraut helps young people build practical skills, confidence and access to future-ready learning beyond textbooks and exams.">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:ital,wght@0,500;0,600;0,700;1,500;1,600&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/css/homepage.css">
  <script src="assets/js/homepage.js" defer></script>
</head>
<body>
  <a class="skip-link" href="#main">Skip to content</a>
  <header class="site-header" id="top">
    <div class="nav-shell">
      <a class="brand" href="index.php" aria-label="AIraut home">
        <img src="assets/airaut-logo.png" alt="AIraut — Rooted in culture, powered by intelligence">
      </a>
      <button class="menu-toggle" type="button" aria-expanded="false" aria-controls="primary-nav" aria-label="Open navigation">
        <span></span><span></span><span></span>
      </button>
      <nav class="primary-nav" id="primary-nav" aria-label="Main navigation">
        <a class="nav-link active" href="#top">Home</a>
        <a class="nav-link" href="#about">About</a>
        <a class="nav-link" href="#capabilities">Our approach</a>
        <a class="nav-link" href="#our-work">Our work</a>
        <a class="nav-link" href="#for-colleges">For colleges</a>
        <a class="nav-platform" href="platform.html"><span aria-hidden="true">↗</span> Platform sign in</a><a class="nav-cta" href="mailto:aishwarya.raut.official@gmail.com?subject=AIraut%20partnership%20conversation">Get in touch</a>
      </nav>
    </div>
  </header>

  <main id="main">
    <section class="hero section-wrap" aria-labelledby="hero-title">
      <div class="hero-copy">
        <p class="eyebrow"><span class="eyebrow-dot"></span> Young people. Real skills. Brighter possibilities.</p>
        <h1 id="hero-title">Education should prepare us for life, <em>not just exams.</em></h1>
        <p class="hero-lede">We help young people build practical skills, confidence and opportunities to navigate a changing world — beyond textbooks, beyond degrees, and beyond limitations.</p>
        <div class="hero-actions">
          <a class="button button-primary" href="platform.html"><span aria-hidden="true">↗</span> Enter the platform</a>
          <a class="button button-quiet" href="#capabilities">Explore our approach <span aria-hidden="true">→</span></a>
        </div>
        <div class="hero-note"><span class="note-star" aria-hidden="true">✳</span> For students, faculty and institutions.</div>
      </div>
      <div class="hero-visual">
        <div class="photo-frame">
          <img src="assets/students-collaborating-concept.jpg" alt="Students collaborating around a shared project" fetchpriority="high">
          <span class="photo-sticker sticker-top">Ideas grow<br>when shared <span aria-hidden="true">↘</span></span>
          <span class="photo-caption"><span class="caption-mark" aria-hidden="true">✳</span><span><strong>Learn together.</strong><br>Build what comes next.</span></span>
        </div>
        <span class="scribble scribble-left" aria-hidden="true">Different<br>journeys.<br>Brighter futures.</span>
        <svg class="hero-underline" viewBox="0 0 500 42" role="presentation" aria-hidden="true"><path d="M5 23 C110 3, 180 37, 270 18 S405 6, 495 17"/></svg>
        <span class="hero-orbit orbit-one" aria-hidden="true"></span>
        <span class="hero-orbit orbit-two" aria-hidden="true"></span>
      </div>
    </section>

    <section class="capabilities section-wrap" id="capabilities" aria-labelledby="capabilities-title">
      <div class="section-heading capabilities-heading">
        <div>
          <p class="eyebrow">Our approach</p>
          <h2 id="capabilities-title">The core skills for <em>a changing world.</em></h2>
        </div>
        <p class="heading-aside">We focus on human capabilities that help young people learn, grow and create meaningful opportunities.</p>
      </div>
      <div class="skill-grid">
        <button class="skill-card skill-yellow" type="button" aria-expanded="false">
          <span class="skill-icon" aria-hidden="true">
            <svg viewBox="0 0 48 48"><path d="M24 40V24M24 29c-8 0-13-5-13-12 8 0 13 5 13 12ZM24 23c0-8 5-13 13-13 0 8-5 13-13 13ZM12 40h24"/></svg>
          </span>
          <span class="skill-name">Confidence</span>
          <span class="skill-summary">Believe in your ability to learn, contribute and grow.</span>
          <span class="skill-more">Confidence helps learners share their ideas, take part and keep going when something feels new.</span>
          <span class="skill-arrow" aria-hidden="true">↗</span>
        </button>
        <button class="skill-card skill-blue" type="button" aria-expanded="false">
          <span class="skill-icon" aria-hidden="true">
            <svg viewBox="0 0 48 48"><path d="M8 10h25a5 5 0 0 1 5 5v13a5 5 0 0 1-5 5H20l-9 6v-6h-3a5 5 0 0 1-5-5V15a5 5 0 0 1 5-5Z"/><path d="M15 19h16M15 25h11"/></svg>
          </span>
          <span class="skill-name">Communication</span>
          <span class="skill-summary">Express ideas clearly, listen and understand others.</span>
          <span class="skill-more">Communication builds the ability to express a thought, listen with care and work through different viewpoints.</span>
          <span class="skill-arrow" aria-hidden="true">↗</span>
        </button>
        <button class="skill-card skill-mint" type="button" aria-expanded="false">
          <span class="skill-icon" aria-hidden="true">
            <svg viewBox="0 0 48 48"><path d="M24 6a10 10 0 0 0-10 10 9 9 0 0 0-5 15 9 9 0 0 0 15 7V6ZM24 6a10 10 0 0 1 10 10 9 9 0 0 1 5 15 9 9 0 0 1-15 7V6Z"/><path d="M17 18h4M27 18h4M17 26h4M27 26h4M20 34h8"/></svg>
          </span>
          <span class="skill-name">Critical thinking</span>
          <span class="skill-summary">Question, analyse and make thoughtful decisions.</span>
          <span class="skill-more">Critical thinking encourages learners to ask questions, consider evidence and make reasoned choices.</span>
          <span class="skill-arrow" aria-hidden="true">↗</span>
        </button>
        <button class="skill-card skill-lilac" type="button" aria-expanded="false">
          <span class="skill-icon" aria-hidden="true">
            <svg viewBox="0 0 48 48"><path d="M17 30c0-4-6-6-6-14a13 13 0 0 1 26 0c0 8-6 10-6 14H17ZM18 35h12M20 40h8"/><path d="M24 1v5M4 16h5M39 16h5M8 5l4 4M40 5l-4 4"/></svg>
          </span>
          <span class="skill-name">Creativity</span>
          <span class="skill-summary">Explore ideas and find new ways to solve problems.</span>
          <span class="skill-more">Creativity makes room for curiosity, experimentation and more than one possible answer.</span>
          <span class="skill-arrow" aria-hidden="true">↗</span>
        </button>
        <button class="skill-card skill-coral" type="button" aria-expanded="false">
          <span class="skill-icon" aria-hidden="true">
            <svg viewBox="0 0 48 48"><circle cx="24" cy="13" r="6"/><circle cx="10" cy="18" r="4"/><circle cx="38" cy="18" r="4"/><path d="M12 39v-5a12 12 0 0 1 24 0v5ZM2 38v-5a8 8 0 0 1 6-8M46 38v-5a8 8 0 0 0-6-8"/></svg>
          </span>
          <span class="skill-name">Collaboration</span>
          <span class="skill-summary">Work with others, share perspectives and build together.</span>
          <span class="skill-more">Collaboration helps learners contribute, respect different perspectives and make progress together.</span>
          <span class="skill-arrow" aria-hidden="true">↗</span>
        </button>
      </div>
      <p class="interaction-hint"><span aria-hidden="true">↗</span> Select a capability to discover more.</p>
    </section>

    <section class="purpose-band" id="about" aria-label="AIraut vision and mission">
      <div class="purpose-image">
        <img src="assets/founder-nse.jpg" alt="AIraut founder sharing the initiative at an event" loading="lazy">
        <span class="image-label">People first. Possibilities always.</span>
      </div>
      <article class="purpose-card vision-card">
        <span class="purpose-symbol" aria-hidden="true">◎</span>
        <p class="eyebrow">Our vision</p>
        <h2>A future where every young person has the opportunity to discover their potential and <em>thrive.</em></h2>
      </article>
      <article class="purpose-card mission-card">
        <span class="purpose-symbol" aria-hidden="true">↗</span>
        <p class="eyebrow">Our mission</p>
        <h2>To make future-ready learning accessible and meaningful, helping young people develop practical skills, confidence and the ability to shape their own futures.</h2>
      </article>
    </section>

    <section class="platform-access section-wrap" id="platform-access" aria-labelledby="platform-access-title">
      <div class="platform-access-intro">
        <p class="eyebrow">Your AIraut space</p>
        <h2 id="platform-access-title">Learning continues <em>here.</em></h2>
        <p>Choose your pathway to access the AIraut platform.</p>
      </div>
      <a class="platform-role role-student" href="student-login.html?role=student">
        <span class="role-icon" aria-hidden="true">♧</span><span><strong>Student sign in</strong><small>Learn · Explore · Grow</small></span><span class="role-arrow" aria-hidden="true">↗</span>
      </a>
      <a class="platform-role role-faculty" href="student-login.html?role=faculty">
        <span class="role-icon" aria-hidden="true">◎</span><span><strong>Faculty sign in</strong><small>Guide · Support · Track</small></span><span class="role-arrow" aria-hidden="true">↗</span>
      </a>
      <a class="platform-role role-institution" href="student-login.html?role=institution">
        <span class="role-icon" aria-hidden="true">⌂</span><span><strong>Institution sign in</strong><small>Partner · Enable · Grow</small></span><span class="role-arrow" aria-hidden="true">↗</span>
      </a>
      <a class="platform-role role-admin" href="student-login.html?role=admin">
        <span class="role-icon" aria-hidden="true">⚙</span><span><strong>Admin sign in</strong><small>Manage · Monitor · Support</small></span><span class="role-arrow" aria-hidden="true">↗</span>
      </a>
    </section>

    <section class="impact section-wrap" id="our-work" aria-labelledby="impact-title">
      <div class="impact-intro">
        <p class="eyebrow">Real experiences. Real learning.</p>
        <h2 id="impact-title">Learning that makes <em>a difference.</em></h2>
        <p>Through early pilots and hands-on learning experiences, AIraut is exploring how young people can build skills, confidence and new possibilities.</p>
        <a class="text-link" href="mailto:aishwarya.raut.official@gmail.com?subject=Learn%20about%20AIraut%27s%20work">Ask about our work <span aria-hidden="true">↗</span></a>
      </div>
      <div class="impact-fact">
        <span class="fact-number">200+</span>
        <span class="fact-label">learners reached through early pilots</span>
      </div>
      <div class="impact-fact impact-fact-note">
        <span class="fact-symbol" aria-hidden="true">✳</span>
        <span class="fact-label">Learning through participation, practice and reflection.</span>
      </div>
    </section>

    <section class="partner-cta section-wrap" id="for-colleges">
      <div class="cta-doodle" aria-hidden="true">Let’s build<br>brighter futures <span>↗</span></div>
      <div>
        <p class="eyebrow">For colleges, educators and partners</p>
        <h2>Be part of <em>what comes next.</em></h2>
        <p>Have a question, an idea or a shared goal? Let's start with a conversation.</p>
      </div>
      <a class="button button-light" href="mailto:aishwarya.raut.official@gmail.com?subject=Let%27s%20talk%20about%20AIraut">Start a conversation <span aria-hidden="true">↗</span></a>
    </section>
  </main>

  <footer class="site-footer">
    <a class="footer-brand" href="#top"><img src="assets/airaut-logo.png" alt="AIraut"></a>
    <p>Rooted in culture. Powered by intelligence. Built around people.</p>
    <div class="footer-links"><a href="#about">Our purpose</a><a href="#capabilities">Our approach</a><a href="platform.html">Platform sign in</a><a href="mailto:aishwarya.raut.official@gmail.com">Contact</a></div>
    <small>© <span id="year">2026</span> AIraut. Learning for life.</small>
  </footer>
</body>
</html>
