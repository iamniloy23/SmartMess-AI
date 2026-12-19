(() => {
  "use strict";

  const config = window.SMARTMESS_CONFIG || {};
  const managerUrl = config.managerPortalUrl || "https://smartmess-ai-manager.vercel.app/";

  document.querySelectorAll("[data-manager-link]").forEach((link) => {
    link.href = managerUrl;
    link.target = "_blank";
    link.rel = "noopener";
  });

  const year = document.getElementById("year");
  if (year) year.textContent = String(new Date().getFullYear());

  // APK links remain intentionally disabled until an official public file is configured.
  const apkUrl = typeof config.studentApkUrl === "string" ? config.studentApkUrl.trim() : "";
  const appVersion = document.getElementById("app-version");
  const downloadButton = document.getElementById("download-apk");
  const downloadUnavailable = document.getElementById("download-unavailable");
  if (appVersion && config.studentAppVersion) appVersion.textContent = config.studentAppVersion;
  if (apkUrl && downloadButton) {
    downloadButton.href = apkUrl;
    downloadButton.hidden = false;
    downloadButton.setAttribute("download", "");
    if (downloadUnavailable) downloadUnavailable.hidden = true;
  } else if (downloadButton) {
    downloadButton.hidden = true;
  }

  // Monthly/yearly pricing switch updates only the displayed proposal.
  const periodButtons = Array.from(document.querySelectorAll("[data-period]"));
  const prices = Array.from(document.querySelectorAll("[data-price]"));
  const periodLabels = Array.from(document.querySelectorAll("[data-price-period]"));

  function setPeriod(period) {
    periodButtons.forEach((button) => {
      const active = button.dataset.period === period;
      button.classList.toggle("active", active);
      button.setAttribute("aria-pressed", active ? "true" : "false");
    });
    prices.forEach((price) => {
      price.textContent = period === "yearly" ? price.dataset.yearly : price.dataset.monthly;
    });
    periodLabels.forEach((label) => {
      label.textContent = period === "yearly" ? "/ year" : "/ month";
    });
  }

  periodButtons.forEach((button) => {
    button.addEventListener("click", () => setPeriod(button.dataset.period));
  });

  // Compact mobile navigation.
  const menuButton = document.querySelector("[data-menu-toggle]");
  const mobileNav = document.querySelector("[data-mobile-nav]");
  if (menuButton && mobileNav) {
    menuButton.addEventListener("click", () => {
      const isOpen = menuButton.getAttribute("aria-expanded") === "true";
      menuButton.setAttribute("aria-expanded", isOpen ? "false" : "true");
      menuButton.setAttribute("aria-label", isOpen ? "Open navigation menu" : "Close navigation menu");
      mobileNav.hidden = isOpen;
    });
    mobileNav.querySelectorAll("a,button").forEach((item) => {
      item.addEventListener("click", () => {
        mobileNav.hidden = true;
        menuButton.setAttribute("aria-expanded", "false");
        menuButton.setAttribute("aria-label", "Open navigation menu");
      });
    });
  }

  // Local search covers only public product information. It never queries private mess data.
  const dialog = document.getElementById("site-search");
  const input = document.getElementById("site-search-input");
  const results = document.getElementById("search-results");
  const openButtons = document.querySelectorAll("[data-search-open]");
  const closeButtons = document.querySelectorAll("[data-search-close]");

  const searchItems = [
    { title: "Manager web portal", description: "Manage residents, meals, payments, reports and mess settings.", href: "#platform", terms: "manager web portal manager dashboard workspace account" },
    { title: "Student mobile app", description: "Residents can plan meals, review balances, duties and updates.", href: "#student-app", terms: "student mobile app android download residents" },
    { title: "Meal planning and serving", description: "Menus, ON/OFF reservations, serving confirmation and ratings.", href: "#features", terms: "meal menu reservation breakfast lunch dinner serving rating" },
    { title: "Rent and shared bills", description: "Track rent, shared expenses, payment submissions and records.", href: "#features", terms: "rent electricity gas bills payment wallet money expenses" },
    { title: "Multiple mess workspaces", description: "Switch between messes while keeping each workspace separate.", href: "#features", terms: "multi mess multiple workspace property operator" },
    { title: "AI receipt OCR", description: "Extract text from receipts and review the details before saving.", href: "#features", terms: "ai receipt ocr scan text extraction" },
    { title: "Plans and proposed pricing", description: "Compare Essential, Growth and Operator pilot plan proposals.", href: "#pricing", terms: "price plan subscription monthly yearly cost package buy" },
    { title: "How to get started", description: "Create a manager account, create a mess and invite residents.", href: "#how-it-works", terms: "register sign up create account onboarding start" },
    { title: "Student app download status", description: "The public APK link will appear once official hosting is enabled.", href: "#student-app", terms: "apk download install update version android mobile" },
    { title: "Trial and checkout status", description: "Pilot pricing is proposed; online payment and activation are not enabled yet.", href: "#pricing", terms: "trial purchase checkout payment activate paid" },
    { title: "Privacy and public mess search", description: "Private mess and resident records are not publicly searchable.", href: "#faq", terms: "privacy public search directory data security private" },
    { title: "Support and common questions", description: "Read answers about access, residents, plans and AI assistance.", href: "#faq", terms: "faq help question support contact" }
  ];

  function renderResults(query) {
    if (!results) return;
    const normalized = query.trim().toLowerCase();
    const matches = normalized
      ? searchItems.filter((item) => (item.title + " " + item.description + " " + item.terms).toLowerCase().includes(normalized))
      : searchItems.slice(0, 4);

    results.replaceChildren();
    const hint = document.createElement("span");
    hint.className = "search-hint";
    hint.textContent = normalized ? (matches.length ? "SEARCH RESULTS" : "NO MATCHES") : "POPULAR TOPICS";
    results.appendChild(hint);

    if (!matches.length) {
      const empty = document.createElement("div");
      empty.className = "search-empty";
      empty.textContent = "No public information matched that search. Try meals, pricing, student app or multi-mess.";
      results.appendChild(empty);
      return;
    }

    matches.slice(0, 7).forEach((item) => {
      const link = document.createElement("a");
      link.href = item.href;
      const title = document.createElement("span");
      title.textContent = item.title;
      const arrow = document.createElement("i");
      arrow.textContent = "↗";
      link.append(title, arrow);
      link.addEventListener("click", closeSearch);
      results.appendChild(link);
    });
  }

  function openSearch() {
    if (!dialog || typeof dialog.showModal !== "function") return;
    dialog.showModal();
    renderResults("");
    window.setTimeout(() => input && input.focus(), 30);
  }

  function closeSearch() {
    if (dialog && dialog.open) dialog.close();
  }

  openButtons.forEach((button) => button.addEventListener("click", openSearch));
  closeButtons.forEach((button) => button.addEventListener("click", closeSearch));
  if (input) input.addEventListener("input", () => renderResults(input.value));
  if (dialog) {
    dialog.addEventListener("click", (event) => {
      if (event.target === dialog) closeSearch();
    });
  }

  document.addEventListener("keydown", (event) => {
    const isShortcut = (event.metaKey || event.ctrlKey) && event.key.toLowerCase() === "k";
    if (isShortcut) {
      event.preventDefault();
      openSearch();
    }
    if (event.key === "/" && !event.metaKey && !event.ctrlKey && !event.altKey) {
      const target = event.target;
      const editing = target && (target.tagName === "INPUT" || target.tagName === "TEXTAREA" || target.isContentEditable);
      if (!editing) {
        event.preventDefault();
        openSearch();
      }
    }
  });

  // Reveal key content as it enters the viewport. Reduced-motion users see everything immediately.
  if ("IntersectionObserver" in window && !window.matchMedia("(prefers-reduced-motion: reduce)").matches) {
    const revealTargets = document.querySelectorAll(
      ".hero-copy,.hero-art,.intro-strip-inner,.section-heading,.platform-card,.feature-card,.step-item,.ai-copy,.ai-art,.price-card,.student-copy,.student-visual,.faq-intro,.faq-item,.closing-copy,.closing-action"
    );
    const observer = new IntersectionObserver((entries, currentObserver) => {
      entries.forEach((entry) => {
        if (entry.isIntersecting) {
          entry.target.classList.add("is-visible");
          currentObserver.unobserve(entry.target);
        }
      });
    }, { threshold: 0.08, rootMargin: "0px 0px -35px 0px" });
    revealTargets.forEach((element, index) => {
      element.style.setProperty("--reveal-delay", `${(index % 4) * 75}ms`);
      element.classList.add("reveal-ready");
      observer.observe(element);
    });
  }

  renderResults("");
})();