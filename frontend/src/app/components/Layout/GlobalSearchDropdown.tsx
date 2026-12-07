import React, { useState, useEffect, useRef, useMemo } from 'react';
import { useNavigate } from 'react-router';
import { AppIcon, ICON_STROKE_WIDTH } from '../ui/AppIcon';
import {
  searchAPI,
  patientsAPI,
  incidentsAPI,
  inventoryAPI,
  type GlobalSearchResultItem,
} from '../../../lib/services/api';
import { getStoredUser, isSystemAdminRole } from '../../../lib/auth/roleAccess';

interface FlattenedItem {
  id: string;
  category: string;
  title: string;
  subtitle?: string;
  url: string;
  icon: React.ReactNode;
}

export function GlobalSearchDropdown() {
  const navigate = useNavigate();
  const containerRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<HTMLInputElement>(null);
  const listRef = useRef<HTMLDivElement>(null);

  const [isOpen, setIsOpen] = useState(false);
  const [query, setQuery] = useState('');
  const [debouncedQuery, setDebouncedQuery] = useState('');
  const [isLoading, setIsLoading] = useState(false);
  const [selectedIndex, setSelectedIndex] = useState(0);
  const [results, setResults] = useState<{
    patients: GlobalSearchResultItem[];
    incidents: GlobalSearchResultItem[];
    pep_schedules: GlobalSearchResultItem[];
    inventory: GlobalSearchResultItem[];
    users: GlobalSearchResultItem[];
    navigation: GlobalSearchResultItem[];
  }>({
    patients: [],
    incidents: [],
    pep_schedules: [],
    inventory: [],
    users: [],
    navigation: [],
  });

  // Global Ctrl+K / Cmd+K shortcut listener to focus and open
  useEffect(() => {
    const handleGlobalKeyDown = (e: KeyboardEvent) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        inputRef.current?.focus();
        inputRef.current?.select();
        setIsOpen(true);
      }
    };
    window.addEventListener('keydown', handleGlobalKeyDown);
    return () => window.removeEventListener('keydown', handleGlobalKeyDown);
  }, []);

  // Click outside listener to close dropdown
  useEffect(() => {
    const handleClickOutside = (event: MouseEvent) => {
      if (containerRef.current && !containerRef.current.contains(event.target as Node)) {
        setIsOpen(false);
      }
    };
    document.addEventListener('mousedown', handleClickOutside);
    return () => document.removeEventListener('mousedown', handleClickOutside);
  }, []);

  // Debounce search input
  useEffect(() => {
    const handler = setTimeout(() => {
      setDebouncedQuery(query.trim());
    }, 200);

    return () => clearTimeout(handler);
  }, [query]);

  // Fetch search results (with automatic fallback to active module APIs)
  useEffect(() => {
    if (!debouncedQuery) {
      setResults({
        patients: [],
        incidents: [],
        pep_schedules: [],
        inventory: [],
        users: [],
        navigation: [],
      });
      setIsLoading(false);
      setSelectedIndex(0);
      return;
    }

    const controller = new AbortController();
    setIsLoading(true);

    const performSearch = async () => {
      // 1. Try dedicated backend /api/global-search endpoint first
      try {
        const res = await searchAPI.globalSearch(debouncedQuery, controller.signal);
        if (res && res.success && res.data) {
          setResults(res.data);
          setSelectedIndex(0);
          setIsLoading(false);
          return;
        }
      } catch (err: unknown) {
        if (err instanceof DOMException && err.name === 'AbortError') return;
        // Dedicated endpoint error (e.g. 404 if server not yet updated), proceed to fallback
      }

      // 2. Direct fallback using active module endpoints (guaranteed to match existing database records)
      try {
        const currentUserRole = getStoredUser()?.role;
        const canAccessClinical = !isSystemAdminRole(currentUserRole);
        const lowerQuery = debouncedQuery.toLowerCase();
        const [patientsRes, incidentsRes, inventoryRes] = canAccessClinical
          ? await Promise.allSettled([
              patientsAPI.getAll({ search: debouncedQuery, per_page: 10 }, controller.signal),
              incidentsAPI.getAll({ search: debouncedQuery, per_page: 10 }, controller.signal),
              inventoryAPI.getAll(),
            ])
          : [
              { status: 'rejected' as const, reason: null },
              { status: 'rejected' as const, reason: null },
              { status: 'rejected' as const, reason: null },
            ];

        const patients: GlobalSearchResultItem[] = [];
        if (
          patientsRes.status === 'fulfilled' &&
          patientsRes.value?.success &&
          Array.isArray(patientsRes.value.data)
        ) {
          patientsRes.value.data.slice(0, 5).forEach((p: any) => {
            const name =
              p.display_name ||
              p.full_name ||
              `${p.first_name || ''} ${p.last_name || ''}`.trim() ||
              'Patient';
            const details: string[] = [];
            if (p.age !== null && p.age !== undefined) details.push(`${p.age} yrs old`);
            if (p.sex) details.push(p.sex);
            const brgy = p.residence_barangay || p.barangay?.name;
            if (brgy) details.push(brgy);
            patients.push({
              id: p.id,
              title: name,
              subtitle: details.join(' • '),
              contact: p.contact_number,
              url: `/patients/${p.id}`,
            });
          });
        }

        const incidents: GlobalSearchResultItem[] = [];
        if (
          incidentsRes.status === 'fulfilled' &&
          incidentsRes.value?.success &&
          Array.isArray(incidentsRes.value.data)
        ) {
          incidentsRes.value.data.slice(0, 5).forEach((inc: any) => {
            const caseCode =
              inc.case_code || inc.incident_number || `INC-${String(inc.id).padStart(5, '0')}`;
            const patientName = inc.patient_name || inc.patient?.full_name || '';
            const details: string[] = [];
            if (patientName) details.push(`Patient: ${patientName}`);
            if (inc.animal_type) details.push(inc.animal_type);
            if (inc.who_category) details.push(inc.who_category);
            if (inc.incident_date) details.push(inc.incident_date);
            incidents.push({
              id: inc.id,
              title: `${caseCode}${patientName ? ` (${patientName})` : ''}`,
              subtitle: details.join(' • '),
              url: `/incidents/${inc.id}`,
            });
          });
        }

        const inventory: GlobalSearchResultItem[] = [];
        if (
          inventoryRes.status === 'fulfilled' &&
          inventoryRes.value?.success &&
          Array.isArray(inventoryRes.value.data)
        ) {
          inventoryRes.value.data
            .filter((item: any) => {
              const name = String(item.item_name || '').toLowerCase();
              const brand = String(item.brand || '').toLowerCase();
              const type = String(item.item_type || '').toLowerCase();
              return name.includes(lowerQuery) || brand.includes(lowerQuery) || type.includes(lowerQuery);
            })
            .slice(0, 5)
            .forEach((item: any) => {
              inventory.push({
                id: item.id,
                title: item.item_name + (item.brand ? ` (${item.brand})` : ''),
                subtitle: `${item.item_type || 'Supply'} • ${item.current_stock ?? 0} ${item.unit || 'units'} in stock`,
                url: '/inventory',
              });
            });
        }

        const navPages = [
          { title: 'Dashboard', subtitle: 'Operations overview, key metrics and charts', url: '/dashboard', keywords: 'dashboard home overview stats' },
          { title: 'Patient Registry', subtitle: 'Search, view, and add patient profiles', url: '/patients', keywords: 'patient registry list records persons' },
          { title: 'Incident Management', subtitle: 'Review logged animal bites and exposures', url: '/incidents', keywords: 'incidents cases animal bite management list' },
          { title: 'New Incident Report', subtitle: 'Log an animal bite or rabies exposure case', url: '/incidents/new', keywords: 'new incident report add log' },
          { title: 'PEP Vaccination Schedule', subtitle: 'Track Day 0, 3, 7, 14, 28 doses and completion', url: '/pep-schedule', keywords: 'pep schedule vaccines doses appointments' },
          { title: 'Inventory & Stocks', subtitle: 'Track anti-rabies vials, serums, lots, and expiry', url: '/inventory', keywords: 'inventory stock vaccines vials medicine' },
          { title: 'GIS Heatmap & Map', subtitle: 'High-risk barangays and spatial bite density', url: '/gis-map', keywords: 'gis map heatmap spatial' },
          { title: 'Reports Generation', subtitle: 'Generate and export DOH clinic summaries and CSVs', url: '/reports', keywords: 'reports export csv pdf summary' },
        ];
        const lower = debouncedQuery.toLowerCase();
        const navigation = navPages.filter(
          (nav) =>
            nav.title.toLowerCase().includes(lower) ||
            nav.subtitle.toLowerCase().includes(lower) ||
            nav.keywords.toLowerCase().includes(lower)
        );

        setResults({
          patients,
          incidents,
          pep_schedules: [],
          inventory,
          users: [],
          navigation,
        });
        setSelectedIndex(0);
      } catch (fallbackErr: unknown) {
        if (fallbackErr instanceof DOMException && fallbackErr.name === 'AbortError') return;
        console.error('Fallback search failed:', fallbackErr);
      } finally {
        setIsLoading(false);
      }
    };

    performSearch();
    return () => controller.abort();
  }, [debouncedQuery]);

  // Flatten results for keyboard navigation
  const flattenedItems = useMemo<FlattenedItem[]>(() => {
    const items: FlattenedItem[] = [];

    // If query is empty, show default quick navigation items
    if (!debouncedQuery) {
      const defaultNav: FlattenedItem[] = [
        {
          id: 'def-dash',
          category: 'Quick Links',
          title: 'Dashboard Overview',
          subtitle: 'Go to main clinic operational overview and stats',
          url: '/dashboard',
          icon: <AppIcon name="compass" size={16} className="text-primary" />,
        },
        {
          id: 'def-pat',
          category: 'Quick Links',
          title: 'Patient Registry',
          subtitle: 'Browse and search all patient records',
          url: '/patients',
          icon: <AppIcon name="user" size={16} className="text-accent" />,
        },
        {
          id: 'def-inc-new',
          category: 'Quick Links',
          title: 'Log New Incident Report',
          subtitle: 'Create a new animal bite incident entry',
          url: '/incidents/new',
          icon: <AppIcon name="incidents" size={16} className="text-warning" />,
        },
        {
          id: 'def-pep',
          category: 'Quick Links',
          title: 'PEP Schedule Management',
          subtitle: 'View vaccination appointments and pending doses',
          url: '/pep-schedule',
          icon: <AppIcon name="pepSchedule" size={16} className="text-primary" />,
        },
        {
          id: 'def-inv',
          category: 'Quick Links',
          title: 'Vaccine & Supply Inventory',
          subtitle: 'Monitor stock levels, batches, and reorders',
          url: '/inventory',
          icon: <AppIcon name="inventory" size={16} className="text-primary" />,
        },
        {
          id: 'def-gis',
          category: 'Quick Links',
          title: 'GIS Heatmap & Map',
          subtitle: 'View high-risk barangays and spatial bite map',
          url: '/gis-map',
          icon: <AppIcon name="gisMap" size={16} className="text-destructive" />,
        },
      ];
      return defaultNav;
    }

    // 1. Patients
    results.patients.forEach((p, idx) => {
      items.push({
        id: `pat-${p.id || idx}`,
        category: 'Patients',
        title: p.title,
        subtitle: p.subtitle,
        url: p.url,
        icon: <AppIcon name="user" size={16} className="text-accent" />,
      });
    });

    // 2. Bite Incidents
    results.incidents.forEach((inc, idx) => {
      items.push({
        id: `inc-${inc.id || idx}`,
        category: 'Bite Incidents',
        title: inc.title,
        subtitle: inc.subtitle,
        url: inc.url,
        icon: <AppIcon name="incidents" size={16} className="text-warning" />,
      });
    });

    // 3. PEP Schedules
    results.pep_schedules.forEach((sched, idx) => {
      items.push({
        id: `sched-${sched.id || idx}`,
        category: 'PEP Schedules',
        title: sched.title,
        subtitle: sched.subtitle,
        url: sched.url,
        icon: <AppIcon name="pepSchedule" size={16} className="text-primary" />,
      });
    });

    // 4. Inventory
    results.inventory.forEach((inv, idx) => {
      items.push({
        id: `inv-${inv.id || idx}`,
        category: 'Inventory',
        title: inv.title,
        subtitle: inv.subtitle,
        url: inv.url,
        icon: <AppIcon name="inventory" size={16} className="text-primary" />,
      });
    });

    // 5. Users
    if (results.users && results.users.length > 0) {
      results.users.forEach((u, idx) => {
        items.push({
          id: `usr-${u.id || idx}`,
          category: 'Users',
          title: u.title,
          subtitle: u.subtitle,
          url: u.url,
          icon: <AppIcon name="shield" size={16} className="text-primary" />,
        });
      });
    }

    // 6. Navigation
    results.navigation.forEach((nav, idx) => {
      items.push({
        id: `nav-${idx}`,
        category: 'Navigation',
        title: nav.title,
        subtitle: nav.subtitle,
        url: nav.url,
        icon: <AppIcon name="compass" size={16} className="text-primary" />,
      });
    });

    return items;
  }, [debouncedQuery, results]);

  const handleSelectItem = (item: FlattenedItem) => {
    setIsOpen(false);
    navigate(item.url);
  };

  // Keyboard navigation inside input/dropdown
  const handleKeyDown = (e: React.KeyboardEvent<HTMLInputElement>) => {
    if (!isOpen) {
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        setIsOpen(true);
      }
      return;
    }

    if (e.key === 'ArrowDown') {
      e.preventDefault();
      setSelectedIndex((prev) => (prev < flattenedItems.length - 1 ? prev + 1 : 0));
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      setSelectedIndex((prev) => (prev > 0 ? prev - 1 : flattenedItems.length - 1));
    } else if (e.key === 'Enter') {
      e.preventDefault();
      if (flattenedItems[selectedIndex]) {
        handleSelectItem(flattenedItems[selectedIndex]);
      }
    } else if (e.key === 'Escape') {
      e.preventDefault();
      setIsOpen(false);
      inputRef.current?.blur();
    }
  };

  // Auto scroll active item into view
  useEffect(() => {
    if (!listRef.current) return;
    const activeEl = listRef.current.querySelector<HTMLElement>(`[data-index="${selectedIndex}"]`);
    if (activeEl) {
      activeEl.scrollIntoView({ block: 'nearest' });
    }
  }, [selectedIndex]);

  const hasResults = flattenedItems.length > 0;

  // Group items by category for rendering
  const groupedCategories = flattenedItems.reduce<Record<string, FlattenedItem[]>>((acc, item) => {
    if (!acc[item.category]) {
      acc[item.category] = [];
    }
    acc[item.category].push(item);
    return acc;
  }, {});

  return (
    <div ref={containerRef} className="relative w-full max-w-xl lg:max-w-2xl">
      {/* Search Input Box (type="text" to prevent duplicate browser native 'x' button) */}
      <div className="relative flex items-center">
        <AppIcon name="search" preset="input" className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-muted-foreground transition-colors" />
        <input
          ref={inputRef}
          type="text"
          value={query}
          onChange={(e) => {
            setQuery(e.target.value);
            setIsOpen(true);
          }}
          onFocus={() => setIsOpen(true)}
          onKeyDown={handleKeyDown}
          placeholder="Search BITEMAP (patients, bite incidents, schedules, inventory...)"
          className="h-10 w-full rounded-full border border-input bg-input-background pl-10 pr-24 text-sm shadow-xs transition-all placeholder:text-muted-foreground/80 focus:border-primary/60 focus:bg-background focus:outline-none focus:ring-2 focus:ring-primary/20"
        />

        <div className="absolute right-3 top-1/2 -translate-y-1/2 flex items-center gap-1.5">
          {isLoading && (
            <AppIcon name="loader" size={16} className="animate-spin text-primary" />
          )}

          {query && (
            <button
              type="button"
              onClick={() => {
                setQuery('');
                inputRef.current?.focus();
              }}
              className="rounded-full p-1 text-muted-foreground hover:bg-muted hover:text-foreground transition-colors"
              aria-label="Clear search"
            >
              <AppIcon name="close" size={14} />
            </button>
          )}

          <kbd className="pointer-events-none hidden sm:inline-flex h-5 items-center gap-0.5 rounded border border-border bg-muted/80 px-1.5 font-mono text-xs font-medium text-muted-foreground">
            <span className="text-[11px]">Ctrl</span>K
          </kbd>
        </div>
      </div>

      {/* Dropdown Menu (NOT modal, attached directly underneath the search bar) */}
      {isOpen && (
        <div className="absolute left-0 right-0 top-full mt-2 z-[1050] overflow-hidden rounded-2xl border border-border bg-card shadow-2xl shadow-slate-900/15 ring-1 ring-black/5 animate-in fade-in-0 zoom-in-95 duration-100">
          <div
            ref={listRef}
            className="max-h-[460px] overflow-y-auto p-2 scroll-smooth divide-y divide-border/40"
          >
            {isLoading && !hasResults && (
              <div className="py-10 text-center">
                <AppIcon name="loader" size={20} className="animate-spin text-primary mx-auto mb-2" />
                <p className="text-sm text-muted-foreground">Searching database...</p>
              </div>
            )}

            {!isLoading && debouncedQuery && !hasResults && (
              <div className="py-10 text-center px-4">
                <div className="mx-auto flex h-9 w-9 items-center justify-center rounded-full bg-muted text-muted-foreground mb-2">
                  <AppIcon name="search" size={16} />
                </div>
                <p className="text-sm font-semibold text-foreground">No matches found</p>
                <p className="text-xs text-muted-foreground mt-1 max-w-sm mx-auto">
                  No records match &ldquo;{debouncedQuery}&rdquo;. Try another name, case code, or inventory item.
                </p>
              </div>
            )}

            {hasResults &&
              Object.entries(groupedCategories).map(([category, items]) => (
                <div key={category} className="py-2 first:pt-1 last:pb-1">
                  <div className="px-3 py-1 text-xs font-bold uppercase tracking-wider text-muted-foreground">
                    {category}
                  </div>
                  <div className="space-y-0.5 mt-1">
                    {items.map((item) => {
                      const overallIndex = flattenedItems.findIndex((fi) => fi.id === item.id);
                      const isSelected = overallIndex === selectedIndex;

                      return (
                        <button
                          key={item.id}
                          type="button"
                          data-index={overallIndex}
                          onClick={() => handleSelectItem(item)}
                          onMouseEnter={() => setSelectedIndex(overallIndex)}
                          className={`w-full flex items-center gap-3 px-3 py-2 rounded-xl text-left transition-all ${
                            isSelected
                              ? 'bg-primary/10 text-primary-dark font-medium shadow-2xs'
                              : 'hover:bg-muted/60 text-foreground'
                          }`}
                        >
                          <div
                            className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border ${
                              isSelected
                                ? 'bg-primary/20 border-primary/30'
                                : 'bg-muted/80 border-border/60'
                            }`}
                          >
                            {item.icon}
                          </div>
                          <div className="min-w-0 flex-1">
                            <p className="text-sm font-semibold truncate leading-snug">
                              {item.title}
                            </p>
                            {item.subtitle && (
                              <p className="text-xs text-muted-foreground truncate mt-0.5">
                                {item.subtitle}
                              </p>
                            )}
                          </div>
                          {isSelected ? (
                            <div className="flex items-center gap-1 text-primary text-xs font-semibold shrink-0">
                              <span className="hidden sm:inline">Go</span>
                              <AppIcon name="enter" size={14} strokeWidth={ICON_STROKE_WIDTH} />
                            </div>
                          ) : (
                            <AppIcon name="forward" size={14} className="text-muted-foreground/40" />
                          )}
                        </button>
                      );
                    })}
                  </div>
                </div>
              ))}
          </div>

          {/* Bottom subtle shortcut hints */}
          <div className="flex items-center justify-between border-t border-border/60 bg-muted/30 px-3.5 py-2 text-xs text-muted-foreground">
            <div className="flex items-center gap-2.5">
              <span className="flex items-center gap-1">
                <kbd className="rounded border border-border bg-background px-1 py-0.5 font-mono text-[11px]">↑↓</kbd>
                <span>navigate</span>
              </span>
              <span className="flex items-center gap-1">
                <kbd className="rounded border border-border bg-background px-1 py-0.5 font-mono text-[11px]">↵</kbd>
                <span>select</span>
              </span>
              <span className="flex items-center gap-1">
                <kbd className="rounded border border-border bg-background px-1 py-0.5 font-mono text-[11px]">esc</kbd>
                <span>close</span>
              </span>
            </div>
            <span className="text-xs text-muted-foreground/75 font-medium">
              Global Search
            </span>
          </div>
        </div>
      )}
    </div>
  );
}
