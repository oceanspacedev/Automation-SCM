<template>
  <div class="min-h-screen bg-white dark:bg-[#0B1120] text-gray-900 dark:text-slate-100 flex flex-col font-sans transition-colors">
    <!-- Header & Active Company Bar (Hidden on Login Page & Standalone Public Pages) -->
    <header
      v-if="!isStandalonePage"
      class="border-b border-gray-200 dark:border-slate-800 bg-white/95 dark:bg-slate-900/95 backdrop-blur-md sticky top-0 z-40 transition-colors"
    >
      <div class="flex items-center border-b border-gray-100 bg-white px-4 py-1.5 text-xs dark:border-slate-800 dark:bg-slate-900 sm:px-6">
        <Popover v-if="canSwitchCompany" v-model:open="isCompanySwitcherOpen">
          <PopoverTrigger as-child>
            <button
              type="button"
              class="inline-flex items-center gap-2 rounded-md px-1.5 py-0.5 -ml-1.5 hover:bg-gray-100/80 dark:hover:bg-slate-800/80 transition cursor-pointer min-w-0"
              :title="`${companyName} — klik untuk ganti perusahaan`"
              aria-label="Pilih perusahaan"
            >
              <span class="inline-flex items-center justify-center shrink-0 dark:bg-white/95 dark:rounded dark:px-1.5 dark:py-0.5">
                <img :src="companyLogo" :alt="companyName" class="h-5 w-auto max-w-[76px] object-contain" />
              </span>
              <span class="font-semibold text-gray-800 dark:text-slate-100 truncate">{{ companyName }}</span>
              <ChevronDownIcon
                class="w-3.5 h-3.5 text-gray-400 shrink-0 transition-transform duration-150"
                :class="isCompanySwitcherOpen && 'rotate-180'"
              />
            </button>
          </PopoverTrigger>
          <PopoverContent align="start" :side-offset="6" class="w-64 p-1.5 rounded-xl border border-gray-200 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-lg text-xs space-y-0.5">
            <button
              v-for="option in companyOptions"
              :key="option.slug"
              type="button"
              @click="handleHeaderCompanySwitch(option.slug)"
              class="w-full flex items-center gap-3 px-2.5 py-2 rounded-lg text-left transition cursor-pointer"
              :class="option.slug === companySlug ? 'bg-gray-100 dark:bg-slate-800 text-gray-950 dark:text-white font-semibold' : 'text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800/70'"
            >
              <span class="w-9 h-6 shrink-0 flex items-center justify-center dark:bg-white/95 dark:rounded dark:px-1">
                <img :src="option.logo" :alt="option.name" class="max-h-5 max-w-full w-auto object-contain" />
              </span>
              <span class="min-w-0 flex-1 truncate">{{ option.name }}</span>
              <CheckIcon v-if="option.slug === companySlug" class="w-3.5 h-3.5 text-gray-700 dark:text-slate-200 shrink-0" />
            </button>
          </PopoverContent>
        </Popover>

        <div v-else class="flex items-center gap-2.5 min-w-0">
          <span class="inline-flex items-center justify-center shrink-0 dark:bg-white/95 dark:rounded dark:px-1.5 dark:py-0.5">
            <img :src="companyLogo" :alt="companyName" class="h-5 w-auto max-w-[76px] object-contain" />
          </span>
          <span class="font-semibold text-gray-800 dark:text-slate-100 truncate">{{ companyName }}</span>
        </div>
      </div>
      <div class="w-full mx-auto px-4 sm:px-6">
        <div class="flex justify-between items-center h-16">
          <!-- Layar kecil: tombol menu + nama halaman yang sedang dibuka -->
          <div class="flex lg:hidden items-center gap-2 min-w-0">
            <button
              type="button"
              @click="isMobileNavOpen = true"
              class="w-9 h-9 -ml-1.5 rounded-lg flex items-center justify-center text-gray-700 dark:text-slate-200 hover:bg-gray-100 dark:hover:bg-slate-800 cursor-pointer shrink-0"
              title="Buka menu"
            >
              <MenuIcon class="w-5 h-5" />
            </button>
            <span class="text-sm font-semibold text-gray-900 dark:text-slate-100 truncate">{{ currentPageLabel }}</span>
          </div>

          <div class="hidden lg:flex items-center">
            <!-- Menu utama (layar lebar) -->
            <NavigationMenu>
              <NavigationMenuList class="flex items-center gap-1">
                <!-- Dashboard: menu pertama, terbuka untuk semua pengguna -->
                <NavigationMenuItem>
                  <router-link
                    to="/dashboard"
                    :class="[
                      navigationMenuTriggerStyle(),
                      isActive('/dashboard') && 'bg-gray-100 dark:bg-slate-800 text-gray-900 dark:text-white font-semibold',
                      'dark:text-slate-200 dark:hover:bg-slate-800'
                    ]"
                  >
                    Dashboard
                  </router-link>
                </NavigationMenuItem>

                <!-- 1-4. Draft, Invoice, Form Program, Data Program: dropdown per brand → area -->
                <NavigationMenuItem v-for="menu in areaMenus" :key="menu.path">
                  <Popover :open="openAreaMenu === menu.path" @update:open="(open) => (openAreaMenu = open ? menu.path : null)">
                    <PopoverTrigger as-child>
                      <button
                        type="button"
                        :class="[
                          navigationMenuTriggerStyle(),
                          isActive(menu.path) && 'bg-gray-100 dark:bg-slate-800 text-gray-900 dark:text-white font-semibold',
                          'gap-1.5 dark:text-slate-200 dark:hover:bg-slate-800'
                        ]"
                      >
                        <span>{{ menu.label }}</span>
                        <span v-if="isActive(menu.path) && route.params.brand" class="text-[10px] font-semibold text-gray-500 dark:text-slate-400 uppercase">{{ activeAreaShort ? `${activeBrandName} · ${activeAreaShort}` : activeBrandName }}</span>
                        <ChevronDownIcon
                          class="w-3.5 h-3.5 text-gray-500 dark:text-slate-400 transition-transform duration-200"
                          :class="openAreaMenu === menu.path && 'rotate-180'"
                        />
                      </button>
                    </PopoverTrigger>
                    <PopoverContent
                      align="start"
                      :class="[
                        HAS_MULTI_AREA ? 'w-52' : 'w-44',
                        'max-h-[70vh] overflow-y-auto p-1.5 rounded-xl border border-gray-200 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-xl text-xs',
                      ]"
                    >
                      <!-- MSI (1 area nasional): daftar ringkas cukup per Brand -->
                      <div v-if="!HAS_MULTI_AREA" class="space-y-0.5">
                        <router-link
                          v-for="brand in navBrands"
                          :key="brand.slug"
                          :to="`${menu.path}/${brand.slug}/${AREAS[0].value}`"
                          @click="openAreaMenu = null"
                          :class="[
                            'block px-3 py-2 rounded-lg transition-colors text-xs font-medium truncate',
                            isActive(`${menu.path}/${brand.slug}`) ? 'bg-gray-100 dark:bg-slate-800 text-gray-900 dark:text-white font-semibold' : 'text-gray-700 dark:text-slate-300 hover:bg-gray-100 dark:hover:bg-slate-800 hover:text-gray-900 dark:hover:text-white'
                          ]"
                        >
                          {{ brand.name }}
                        </router-link>
                      </div>

                      <!-- CV TOP (2 area): Brand dari Master Brand, masing-masing Jawa Barat & Jawa Tengah -->
                      <template v-else>
                        <div v-for="(brand, index) in navBrands" :key="brand.slug" :class="index > 0 && 'mt-1.5 pt-1.5 border-t border-gray-100 dark:border-slate-800'">
                          <p class="px-3 pt-1 pb-1 text-[11px] font-semibold text-gray-400 dark:text-slate-500">{{ brand.name }}</p>
                          <router-link
                            v-for="area in AREAS"
                            :key="area.value"
                            :to="`${menu.path}/${brand.slug}/${area.value}`"
                            @click="openAreaMenu = null"
                            :class="[
                              'block px-3 py-1.5 rounded-lg transition-colors text-xs font-medium truncate',
                              isActive(`${menu.path}/${brand.slug}/${area.value}`) ? 'bg-gray-100 dark:bg-slate-800 text-gray-900 dark:text-white font-semibold' : 'text-gray-700 dark:text-slate-300 hover:bg-gray-100 dark:hover:bg-slate-800 hover:text-gray-900 dark:hover:text-white'
                            ]"
                          >
                            {{ area.label }}
                          </router-link>
                        </div>
                      </template>
                    </PopoverContent>
                  </Popover>
                </NavigationMenuItem>

                <!-- 5. Dropdown Riwayat -->
                <NavigationMenuItem v-if="canAccess('riwayat')">
                  <Popover v-model:open="isRiwayatOpen">
                    <PopoverTrigger as-child>
                      <button
                        type="button"
                        :class="[
                          navigationMenuTriggerStyle(),
                          (isActive('/riwayat-program') || isActive('/riwayat-approval') || isActive('/email-logs')) && 'bg-gray-100 dark:bg-slate-800 text-gray-900 dark:text-white font-semibold',
                          'gap-1.5 dark:text-slate-200 dark:hover:bg-slate-800'
                        ]"
                      >
                        <span>Riwayat</span>
                        <ChevronDownIcon
                          class="w-3.5 h-3.5 text-gray-500 dark:text-slate-400 transition-transform duration-200"
                          :class="isRiwayatOpen && 'rotate-180'"
                        />
                      </button>
                    </PopoverTrigger>
                    <PopoverContent align="start" class="w-48 p-1.5 rounded-xl border border-gray-200 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-xl text-xs space-y-0.5">

                      <router-link
                        v-if="canAccess('riwayat_program')"
                        to="/riwayat-program"
                        @click="isRiwayatOpen = false"
                        :class="[
                          'block px-3 py-2 rounded-lg transition-colors text-xs font-medium',
                          isActive('/riwayat-program') ? 'bg-gray-100 dark:bg-slate-800 text-gray-900 dark:text-white font-semibold' : 'text-gray-700 dark:text-slate-300 hover:bg-gray-100 dark:hover:bg-slate-800 hover:text-gray-900 dark:hover:text-white'
                        ]"
                      >
                        Riwayat Program
                      </router-link>

                      <!-- Alur approval ke telemarketing & AR; ikut hak akses Riwayat Program -->
                      <router-link
                        v-if="canAccess('riwayat_program')"
                        to="/riwayat-approval"
                        @click="isRiwayatOpen = false"
                        :class="[
                          'block px-3 py-2 rounded-lg transition-colors text-xs font-medium',
                          isActive('/riwayat-approval') ? 'bg-gray-100 dark:bg-slate-800 text-gray-900 dark:text-white font-semibold' : 'text-gray-700 dark:text-slate-300 hover:bg-gray-100 dark:hover:bg-slate-800 hover:text-gray-900 dark:hover:text-white'
                        ]"
                      >
                        Riwayat Approval
                      </router-link>

                      <router-link
                        v-if="canAccess('email_logs')"
                        to="/email-logs"
                        @click="isRiwayatOpen = false"
                        :class="[
                          'block px-3 py-2 rounded-lg transition-colors text-xs font-medium',
                          isActive('/email-logs') ? 'bg-gray-100 dark:bg-slate-800 text-gray-900 dark:text-white font-semibold' : 'text-gray-700 dark:text-slate-300 hover:bg-gray-100 dark:hover:bg-slate-800 hover:text-gray-900 dark:hover:text-white'
                        ]"
                      >
                        Riwayat Email
                      </router-link>
                    </PopoverContent>
                  </Popover>
                </NavigationMenuItem>

                <!-- 6. Dropdown Master Data -->
                <NavigationMenuItem v-if="masterColumns.length > 0">
                  <Popover v-model:open="isMasterOpen">
                    <PopoverTrigger as-child>
                      <button
                        type="button"
                        :class="[
                          navigationMenuTriggerStyle(),
                          masterColumns.some((column) => column.some((link) => isActive(link.to))) && 'bg-gray-100 dark:bg-slate-800 text-gray-900 dark:text-white font-semibold',
                          'gap-1.5 dark:text-slate-200 dark:hover:bg-slate-800'
                        ]"
                      >
                        <span>Master</span>
                        <ChevronDownIcon
                          class="w-3.5 h-3.5 text-gray-500 dark:text-slate-400 transition-transform duration-200"
                          :class="isMasterOpen && 'rotate-180'"
                        />
                      </button>
                    </PopoverTrigger>
                    <!-- Dua kolom supaya daftar Master tidak memanjang ke bawah -->
                    <PopoverContent align="start" :class="[masterColumns.length > 1 ? 'w-80' : 'w-48', 'p-1.5 rounded-xl border border-gray-200 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-xl text-xs']">
                      <div :class="['grid gap-1.5 divide-x divide-gray-100 dark:divide-slate-800', masterColumns.length > 1 ? 'grid-cols-2' : 'grid-cols-1']">
                        <div v-for="(column, index) in masterColumns" :key="index" :class="['space-y-0.5', index > 0 && 'pl-1.5']">
                          <router-link
                            v-for="link in column"
                            :key="link.to"
                            :to="link.to"
                            @click="isMasterOpen = false"
                            :class="[
                              'block px-3 py-2 rounded-lg transition-colors text-xs font-medium',
                              isActive(link.to) ? 'bg-gray-100 dark:bg-slate-800 text-gray-900 dark:text-white font-semibold' : 'text-gray-700 dark:text-slate-300 hover:bg-gray-100 dark:hover:bg-slate-800 hover:text-gray-900 dark:hover:text-white'
                            ]"
                          >
                            {{ link.label }}
                          </router-link>
                        </div>
                      </div>
                    </PopoverContent>
                  </Popover>
                </NavigationMenuItem>

                <!-- 7. Dropdown Pengaturan & Sistem -->
                <NavigationMenuItem v-if="pengaturanLinks.length > 0">
                  <Popover v-model:open="isPengaturanOpen">
                    <PopoverTrigger as-child>
                      <button
                        type="button"
                        :class="[
                          navigationMenuTriggerStyle(),
                          pengaturanLinks.some((link) => isActive(link.to)) && 'bg-gray-100 dark:bg-slate-800 text-gray-900 dark:text-white font-semibold',
                          'gap-1.5 dark:text-slate-200 dark:hover:bg-slate-800'
                        ]"
                      >
                        <span>Pengaturan</span>
                        <ChevronDownIcon
                          class="w-3.5 h-3.5 text-gray-500 dark:text-slate-400 transition-transform duration-200"
                          :class="isPengaturanOpen && 'rotate-180'"
                        />
                      </button>
                    </PopoverTrigger>
                    <PopoverContent align="start" class="w-48 p-1.5 rounded-xl border border-gray-200 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-xl text-xs space-y-0.5">
                      <template v-for="(link, index) in pengaturanLinks" :key="link.to">
                        <div v-if="link.danger && index > 0" class="my-1 border-t border-gray-100 dark:border-slate-800"></div>
                        <router-link
                          :to="link.to"
                          @click="isPengaturanOpen = false"
                          :class="[
                            'block px-3 py-2 rounded-lg transition-colors text-xs font-medium',
                            link.danger
                              ? isActive(link.to)
                                ? 'bg-red-50 dark:bg-red-950/40 text-red-700 dark:text-red-300 font-semibold'
                                : 'text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-950/30'
                              : isActive(link.to)
                                ? 'bg-gray-100 dark:bg-slate-800 text-gray-900 dark:text-white font-semibold'
                                : 'text-gray-700 dark:text-slate-300 hover:bg-gray-100 dark:hover:bg-slate-800 hover:text-gray-900 dark:hover:text-white'
                          ]"
                        >
                          {{ link.label }}
                        </router-link>
                      </template>
                    </PopoverContent>
                  </Popover>
                </NavigationMenuItem>
              </NavigationMenuList>
            </NavigationMenu>
          </div>

          <!-- Right: AI Running Indicator & User Profile -->
          <div v-if="user" class="flex items-center shrink-0 gap-3">
            <!-- Persistent AI Background Running Indicator (Visible Across All Menus) -->
            <div v-if="aiStatus.isRunning || aiRecentlyCompleted" class="relative flex items-center">
              <Popover>
                <PopoverTrigger as-child>
                  <button
                    type="button"
                    :class="[
                      'h-9 px-3 rounded-full border transition-all duration-300 flex items-center gap-2 text-xs font-medium cursor-pointer select-none focus:outline-none focus:ring-1 focus:ring-black dark:focus:ring-white',
                      aiStatus.isRunning
                        ? 'bg-emerald-50/90 dark:bg-emerald-950/40 border-emerald-300 dark:border-emerald-800 text-emerald-900 dark:text-emerald-200 shadow-xs hover:bg-emerald-100/90'
                        : 'bg-gray-50 dark:bg-slate-800 border-gray-200 dark:border-slate-700 text-gray-700 dark:text-slate-300 hover:bg-gray-100 dark:hover:bg-slate-700'
                    ]"
                  >
                    <!-- Pulsing indicator dot when running -->
                    <span v-if="aiStatus.isRunning" class="relative flex h-2 w-2">
                      <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                      <span class="relative inline-flex rounded-full h-2 w-2 bg-emerald-500"></span>
                    </span>

                    <BotIcon
                      :class="[
                        'w-4 h-4',
                        aiStatus.isRunning ? 'text-emerald-600 dark:text-emerald-400 animate-pulse' : 'text-gray-500 dark:text-slate-400'
                      ]"
                    />

                    <div class="hidden sm:flex items-center gap-1.5">
                      <span v-if="aiStatus.isRunning" class="font-medium text-emerald-900 dark:text-emerald-200">
                        AI Memproses
                        <span v-if="aiStatus.runningInfo?.total" class="font-mono text-[11px] font-semibold text-emerald-700 dark:text-emerald-400 ml-0.5">
                          ({{ aiStatus.runningInfo.processed }}/{{ aiStatus.runningInfo.total }})
                        </span>
                      </span>
                      <span v-else class="text-gray-700 dark:text-slate-300 font-medium flex items-center gap-1">
                        <CheckCircle2Icon class="w-3.5 h-3.5 text-emerald-600 dark:text-emerald-400" />
                        <span>AI Selesai</span>
                      </span>
                    </div>

                    <Loader2Icon v-if="aiStatus.isRunning" class="w-3.5 h-3.5 text-emerald-600 dark:text-emerald-400 animate-spin ml-0.5" />
                  </button>
                </PopoverTrigger>

                <PopoverContent align="end" class="w-72 p-3.5 rounded-xl border border-gray-200 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-xl text-xs space-y-2.5 text-gray-900 dark:text-slate-100">
                  <div class="flex items-center justify-between border-b border-gray-100 dark:border-slate-800 pb-2">
                    <div class="flex items-center gap-1.5 font-semibold text-gray-900 dark:text-slate-100">
                      <BotIcon class="w-4 h-4 text-emerald-600 dark:text-emerald-400" />
                      <span>Analisis AI di Latar Belakang</span>
                    </div>
                    <span
                      :class="[
                        'px-1.5 py-0.5 rounded text-[10px] font-medium uppercase',
                        aiStatus.isRunning ? 'bg-emerald-100 dark:bg-emerald-950/60 text-emerald-800 dark:text-emerald-300' : 'bg-gray-100 dark:bg-slate-800 text-gray-600 dark:text-slate-400'
                      ]"
                    >
                      {{ aiStatus.isRunning ? 'Aktif' : 'Selesai' }}
                    </span>
                  </div>

                  <div v-if="aiStatus.isRunning" class="space-y-1.5">
                    <div class="flex justify-between text-gray-600 dark:text-slate-400 text-[11px]">
                      <span>Progres dokumen:</span>
                      <span class="font-mono font-semibold text-gray-900 dark:text-slate-100">
                        {{ aiStatus.runningInfo?.processed || 0 }} dari {{ aiStatus.runningInfo?.total || 0 }}
                      </span>
                    </div>

                    <!-- Progress bar -->
                    <div class="w-full bg-gray-100 dark:bg-slate-800 rounded-full h-1.5 overflow-hidden">
                      <div
                        class="bg-emerald-500 h-1.5 rounded-full transition-all duration-300"
                        :style="{ width: progressPercentage + '%' }"
                      ></div>
                    </div>

                    <div v-if="aiStatus.runningInfo?.current_dealer" class="text-[11px] text-gray-500 dark:text-slate-400 truncate pt-0.5">
                      Memeriksa: <span class="font-medium text-gray-800 dark:text-slate-200">{{ aiStatus.runningInfo.current_dealer }}</span>
                    </div>
                  </div>

                  <div v-else class="text-[11px] text-gray-500 dark:text-slate-400">
                    Semua batch dokumen program telah selesai dianalisis.
                  </div>

                  <div class="pt-1 border-t border-gray-100 dark:border-slate-800 flex items-center justify-between text-[11px]">
                    <span class="text-gray-400 dark:text-slate-500 font-mono">Model: {{ aiStatus.currentModel || 'ag/gemini-3-flash' }}</span>
                    <router-link
                      to="/form-program"
                      class="text-gray-900 dark:text-slate-200 hover:text-black dark:hover:text-white font-medium hover:underline flex items-center gap-1"
                    >
                      <span>Ke Form Program</span>
                      <ExternalLinkIcon class="w-3 h-3" />
                    </router-link>
                  </div>
                </PopoverContent>
              </Popover>
            </div>

            <!-- Profile Popover: inisial nama, isi akun, mode gelap & keluar -->
            <Popover>
              <PopoverTrigger as-child>
                <button
                  type="button"
                  class="w-9 h-9 rounded-full overflow-hidden border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 hover:bg-gray-100 dark:hover:bg-slate-700 flex items-center justify-center text-sm font-medium text-gray-700 dark:text-slate-200 transition cursor-pointer focus:outline-none focus:ring-1 focus:ring-gray-900 dark:focus:ring-white"
                  :title="user.name || 'Akun Saya'"
                >
                  <img v-if="user.avatar_url" :src="user.avatar_url" alt="" class="w-full h-full object-cover" />
                  <span v-else>{{ userInitial }}</span>
                </button>
              </PopoverTrigger>
              <PopoverContent align="end" class="w-56 p-1.5 rounded-xl border border-gray-200 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-xl text-sm">
                <div class="px-3 py-2 mb-1 border-b border-gray-100 dark:border-slate-800">
                  <p class="font-medium text-gray-900 dark:text-slate-100 truncate">{{ user.name || 'Admin SCM' }}</p>
                  <p class="text-xs text-gray-500 dark:text-slate-400 truncate mt-0.5">{{ user.email || '-' }}</p>
                </div>

                <router-link
                  to="/profile"
                  :class="[
                    'block px-3 py-2 rounded-lg transition-colors',
                    isActive('/profile') ? 'bg-gray-100 dark:bg-slate-800 text-gray-900 dark:text-white font-medium' : 'text-gray-700 dark:text-slate-300 hover:bg-gray-100 dark:hover:bg-slate-800'
                  ]"
                >
                  Profil
                </router-link>

                <button
                  @click="toggleDarkMode"
                  type="button"
                  class="w-full flex items-center justify-between px-3 py-2 rounded-lg text-gray-700 dark:text-slate-300 hover:bg-gray-100 dark:hover:bg-slate-800 transition-colors cursor-pointer select-none"
                >
                  <span>Mode Gelap</span>
                  <span :class="['w-8 h-[18px] rounded-full p-0.5 flex items-center transition-colors', isDark ? 'bg-gray-900 dark:bg-white' : 'bg-gray-300 dark:bg-slate-700']">
                    <span :class="['w-3.5 h-3.5 rounded-full transition-transform', isDark ? 'translate-x-3.5 bg-white dark:bg-gray-900' : 'bg-white']"></span>
                  </span>
                </button>

                <button
                  @click="handleLogout"
                  type="button"
                  class="w-full flex items-center gap-2 px-3 py-2 rounded-lg text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-950/30 transition-colors cursor-pointer"
                >
                  <LogOutIcon class="w-4 h-4 text-red-500 shrink-0" />
                  <span>Keluar dari Akun</span>
                </button>
              </PopoverContent>
            </Popover>
          </div>
        </div>
      </div>

      <!-- Menu layar kecil: laci dari kiri, setinggi layar, sisa layar digelapkan -->
      <Teleport to="body">
        <Transition
          enter-active-class="transition-opacity duration-200"
          enter-from-class="opacity-0"
          leave-active-class="transition-opacity duration-150"
          leave-to-class="opacity-0"
        >
          <div v-if="isMobileNavOpen" class="lg:hidden fixed inset-0 z-50 bg-black/30" @click="isMobileNavOpen = false"></div>
        </Transition>
        <Transition
          enter-active-class="transition-transform duration-200 ease-out"
          enter-from-class="-translate-x-full"
          leave-active-class="transition-transform duration-150 ease-in"
          leave-to-class="-translate-x-full"
        >
          <aside
            v-if="isMobileNavOpen"
            class="lg:hidden fixed inset-y-0 left-0 z-50 w-72 max-w-[80%] bg-white dark:bg-slate-900 shadow-xl flex flex-col"
          >
            <div class="h-16 px-4 border-b border-gray-200 dark:border-slate-800 flex items-center justify-between gap-2 shrink-0">
              <div class="flex items-center gap-2.5 min-w-0">
                <span class="inline-flex items-center justify-center shrink-0 dark:bg-white/95 dark:rounded dark:px-1.5 dark:py-0.5">
                  <img :src="companyLogo" :alt="companyName" class="h-5 w-auto max-w-[76px] object-contain" />
                </span>
                <span class="text-xs font-semibold text-gray-900 dark:text-slate-100 truncate">{{ companyName }}</span>
              </div>
              <button
                type="button"
                @click="isMobileNavOpen = false"
                class="w-9 h-9 -mr-1.5 rounded-lg flex items-center justify-center text-gray-500 dark:text-slate-400 hover:bg-gray-100 dark:hover:bg-slate-800 cursor-pointer shrink-0"
                title="Tutup menu"
              >
                <XIcon class="w-5 h-5" />
              </button>
            </div>
            <!-- Ganti perusahaan cepat di drawer mobile -->
            <div v-if="canSwitchCompany" class="px-3 py-2 border-b border-gray-100 dark:border-slate-800 space-y-1">
              <button
                v-for="option in companyOptions"
                :key="option.slug"
                type="button"
                @click="isMobileNavOpen = false; handleHeaderCompanySwitch(option.slug)"
                class="w-full flex items-center gap-2.5 px-2.5 py-1.5 rounded-lg text-left text-xs transition cursor-pointer"
                :class="option.slug === companySlug ? 'bg-gray-100 dark:bg-slate-800 text-gray-950 dark:text-white font-semibold' : 'text-gray-600 dark:text-slate-400 hover:bg-gray-50 dark:hover:bg-slate-800/70'"
              >
                <span class="w-8 h-5 shrink-0 flex items-center justify-center dark:bg-white/95 dark:rounded dark:px-1">
                  <img :src="option.logo" :alt="option.name" class="max-h-4 max-w-full w-auto object-contain" />
                </span>
                <span class="min-w-0 flex-1 truncate">{{ option.name }}</span>
                <CheckIcon v-if="option.slug === companySlug" class="w-3.5 h-3.5 shrink-0" />
              </button>
            </div>
      <nav class="flex-1 overflow-y-auto px-3 py-3 space-y-0.5">
        <!-- Dashboard: menu pertama untuk semua pengguna, langsung tanpa sub-menu -->
        <router-link
          to="/dashboard"
          @click="isMobileNavOpen = false"
          :class="[
            'block px-3 py-2.5 rounded-lg text-sm transition-colors hover:bg-gray-100 dark:hover:bg-slate-800',
            isActive('/dashboard') ? 'text-gray-900 dark:text-white font-medium' : 'text-gray-700 dark:text-slate-300'
          ]"
        >
          Dashboard
        </router-link>

        <!-- Sub-menu muncul saat menu diklik -->
        <div v-for="group in mobileNavGroups" :key="group.title">
          <button
            type="button"
            @click="openMobileGroup = openMobileGroup === group.title ? null : group.title"
            :class="[
              'w-full flex items-center justify-between px-3 py-2.5 rounded-lg text-sm transition-colors cursor-pointer',
              group.links.some((link) => isActive(link.to)) ? 'text-gray-900 dark:text-white font-medium' : 'text-gray-700 dark:text-slate-300',
              'hover:bg-gray-100 dark:hover:bg-slate-800'
            ]"
          >
            <span>{{ group.title }}</span>
            <ChevronDownIcon
              class="w-4 h-4 text-gray-400 dark:text-slate-500 transition-transform duration-200"
              :class="openMobileGroup === group.title && 'rotate-180'"
            />
          </button>
          <div v-if="openMobileGroup === group.title" class="pl-3 pb-1 space-y-0.5">
            <router-link
              v-for="link in group.links"
              :key="link.to"
              :to="link.to"
              :class="[
                'block px-3 py-2 rounded-lg text-sm transition-colors',
                isActive(link.to)
                  ? 'bg-gray-100 dark:bg-slate-800 text-gray-900 dark:text-white font-medium'
                  : 'text-gray-600 dark:text-slate-400 hover:bg-gray-100 dark:hover:bg-slate-800'
              ]"
            >
              {{ link.label }}
            </router-link>
          </div>
        </div>
      </nav>

      <!-- Profil & Logout Mobile -->
      <div class="p-3.5 border-t border-gray-100 dark:border-slate-800 space-y-2 mt-auto">
        <div class="px-2 py-1 text-xs">
          <p class="font-medium text-gray-900 dark:text-white">{{ user.name || 'Admin SCM' }}</p>
          <p class="text-gray-500 dark:text-slate-400 truncate text-[11px]">{{ user.email || '-' }}</p>
        </div>
        <button
          @click="handleLogout"
          type="button"
          class="w-full flex items-center gap-2 px-3 py-2 rounded-lg text-sm text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-950/30 transition-colors cursor-pointer"
        >
          <LogOutIcon class="w-4 h-4 text-red-500 shrink-0" />
          <span>Keluar dari Akun</span>
        </button>
      </div>
          </aside>
        </Transition>
      </Teleport>
    </header>

    <!-- Main Content -->
    <main :class="['flex-1 w-full', isStandalonePage ? 'p-0 m-0' : 'mx-auto px-4 sm:px-6 py-5']">
      <router-view :key="`${route.name}-${route.params.brand || ''}-${route.params.area || ''}`" />
    </main>

    <!-- Notifikasi & konfirmasi untuk semua halaman (pengganti alert/confirm browser) -->
    <NotificationHost />

    <!-- Transisi halus saat berpindah perusahaan dari header -->
    <Teleport to="body">
      <Transition
        enter-active-class="transition-opacity duration-200 ease-out"
        enter-from-class="opacity-0"
        leave-active-class="transition-opacity duration-150 ease-in"
        leave-to-class="opacity-0"
      >
        <div
          v-if="switchingTargetCompany"
          class="fixed inset-0 z-[70] bg-white/92 dark:bg-[#0B1120]/92 backdrop-blur-xs flex items-center justify-center p-6"
        >
          <div class="flex flex-col items-center text-center gap-3.5">
            <span class="inline-flex items-center justify-center dark:bg-white/95 dark:rounded-xl dark:px-4 dark:py-3">
              <img :src="switchingTargetCompany.logo" :alt="switchingTargetCompany.name" class="h-12 w-auto max-w-[180px] object-contain" />
            </span>
            <div class="flex items-center gap-2 text-xs text-gray-500 dark:text-slate-400">
              <span class="h-3 w-3 border-2 border-gray-300 border-t-gray-700 dark:border-slate-600 dark:border-t-slate-200 rounded-full animate-spin"></span>
              <span>{{ switchingTargetCompany.name }}</span>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>
  </div>
</template>

<script setup>
import { useCompany } from './composables/useCompany';
const { companySlug, companyName, companyLogo, getCompanyMeta, switchCompany } = useCompany();
import { ref, reactive, computed, watch, onMounted, onUnmounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import axios from 'axios';
import { useAuth } from '@/composables/useAuth';
import { canAccess as canAccessFeature } from '@/lib/access';
import { useTheme } from '@/composables/useTheme';
import { AREAS, HAS_MULTI_AREA, findArea } from '@/composables/useArea';
import { DEFAULT_BRAND, brandName, useBrands } from '@/composables/useBrands';
import {
  NavigationMenu,
  NavigationMenuItem,
  NavigationMenuLink,
  NavigationMenuList,
  navigationMenuTriggerStyle,
} from '@/components/ui/navigation-menu';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import NotificationHost from '@/components/NotificationHost.vue';
import {
  Bot as BotIcon,
  Check as CheckIcon,
  CheckCircle2 as CheckCircle2Icon,
  Loader2 as Loader2Icon,
  ExternalLink as ExternalLinkIcon,
  ChevronDown as ChevronDownIcon,
  Menu as MenuIcon,
  X as XIcon,
  LogOut as LogOutIcon,
} from 'lucide-vue-next';

const route = useRoute();
const router = useRouter();
const { user, logout } = useAuth();
const { isDark, toggleDarkMode, initTheme } = useTheme();

const isRiwayatOpen = ref(false);
const isMasterOpen = ref(false);
const isPengaturanOpen = ref(false);
const isCompanySwitcherOpen = ref(false);
const switchingTargetCompany = ref(null);

// Menu yang datanya dipisah per area: dropdown Jawa Barat / Jawa Tengah
const areaMenus = computed(() => [
  { label: 'Draft', path: '/drafts', feature: 'drafts' },
  { label: 'Invoice', path: '/invoices', feature: 'invoices' },
  { label: 'Form Program', path: '/form-program', feature: 'form_program' },
  { label: 'Data Program', path: '/data-program', feature: 'data_program' },
].filter((menu) => canAccess(menu.feature)));
const openAreaMenu = ref(null);

const activeAreaShort = computed(() => findArea(route.params.area).short);

// Brand dari Master Brand (yang aktif) untuk menu; Realme tetap tampil selama daftar belum termuat
const { activeBrands, loadBrands } = useBrands();
const navBrands = computed(() => (activeBrands.value.length ? activeBrands.value : [{ slug: DEFAULT_BRAND, name: brandName(DEFAULT_BRAND) }]));
const activeBrandName = computed(() => brandName(route.params.brand));

// Huruf pertama nama akun untuk tombol menu profil
const userInitial = computed(() => (user.value?.name || user.value?.email || 'A').trim().charAt(0).toUpperCase());

const companyOptions = computed(() => {
  const slugs = Array.isArray(user.value?.accessible_companies) && user.value.accessible_companies.length
    ? user.value.accessible_companies
    : [companySlug];
  return slugs.map((slug) => getCompanyMeta(slug));
});
const canSwitchCompany = computed(() => companyOptions.value.length > 1);

const handleHeaderCompanySwitch = (slug) => {
  isCompanySwitcherOpen.value = false;
  if (!slug || slug === companySlug || switchingTargetCompany.value) return;
  switchingTargetCompany.value = getCompanyMeta(slug);
  setTimeout(() => {
    switchCompany(slug);
  }, 260);
};

const syncBrowserBranding = () => {
  if (route.path === '/login') {
    document.title = 'SCM · Masuk';
    return;
  }
  document.title = `SCM · ${companyName.value}`;
  const link = document.querySelector("link[rel~='icon']");
  if (link && companyLogo.value) {
    link.setAttribute('href', companyLogo.value);
  }
};

const isLoginPage = computed(() => route.path === '/login');
const isStandalonePage = computed(() => {
  return (
    route.meta?.isStandalone === true ||
    route.path === '/login'
  );
});

const isActive = (path) => {
  if (path === '/dashboard') {
    return route.path === '/' || route.path === '/dashboard';
  }
  return route.path.startsWith(path);
};

// Role & Permission Access Control (sama dengan yang dipakai router)
const canAccess = (feature) => canAccessFeature(user.value, feature);

// Menu Master hanya berisi data referensi bisnis, seimbang 2 kolom
const masterColumns = computed(() => [
  [
    canAccess('master_program') && { label: 'Brand', to: '/brands' },
    canAccess('master_program') && { label: 'Program', to: '/programs' },
    canAccess('master_program') && { label: 'Region', to: '/regions' },
    canAccess('master_program') && { label: 'AR', to: '/ar' },
  ],
  [
    canAccess('master_dealer') && { label: 'Dealer', to: '/dealers' },
    canAccess('master_customer') && { label: 'Badan Usaha', to: '/badan-usaha' },
    canSwitchCompany.value && { label: 'Perusahaan', to: '/companies' },
    canAccess('master_program') && { label: 'Tim Pajak, SCM & AP', to: '/tim-pajak-scm' },
  ],
].map((column) => column.filter(Boolean)).filter((column) => column.length > 0));

// Menu Pengaturan khusus pengelolaan akun, hak akses, jadwal, dan pemeliharaan sistem
const pengaturanLinks = computed(() => [
  canAccess('master_user') && { label: 'User', to: '/users' },
  user.value?.role === 'admin' && { label: 'Role Permission', to: '/role-permissions' },
  canAccess('master_user') && { label: 'Jadwal Otomatis', to: '/jadwal-otomatis' },
  user.value?.role === 'admin' && { label: 'Laravel Logs', to: '/laravel-logs' },
  user.value?.role === 'admin' && { label: 'Reset Data', to: '/reset-data', danger: true },
].filter(Boolean));

// Menu layar kecil: semua menu navigasi atas, dikelompokkan seperti dropdown desktop
const isMobileNavOpen = ref(false);
const openMobileGroup = ref(null);

const mobileNavGroups = computed(() => {
  const areaLinks = (path) => HAS_MULTI_AREA
    ? navBrands.value.flatMap((brand) => AREAS.map((area) => ({
        label: `${brand.name} · ${area.label}`,
        to: `${path}/${brand.slug}/${area.value}`,
      })))
    : navBrands.value.map((brand) => ({
        label: brand.name,
        to: `${path}/${brand.slug}/${AREAS[0].value}`,
      }));

  return [
    ...areaMenus.value.map((menu) => ({ title: menu.label, path: menu.path, links: areaLinks(menu.path) })),
    canAccess('riwayat') && {
      title: 'Riwayat',
      links: [
        canAccess('riwayat_program') && { label: 'Riwayat Program', to: '/riwayat-program' },
        canAccess('riwayat_program') && { label: 'Riwayat Approval', to: '/riwayat-approval' },
        canAccess('email_logs') && { label: 'Riwayat Email', to: '/email-logs' },
      ],
    },
    masterColumns.value.length > 0 && { title: 'Master', links: masterColumns.value.flat() },
    pengaturanLinks.value.length > 0 && { title: 'Pengaturan', links: pengaturanLinks.value },
  ]
    .filter(Boolean)
    .map((group) => ({ ...group, links: group.links.filter(Boolean) }))
    .filter((group) => group.links.length > 0);
});

// Nama halaman yang sedang dibuka, mis. "Form Program · Jawa Barat"
const currentPageLabel = computed(() => {
  for (const group of mobileNavGroups.value) {
    const link = group.links.find((item) => isActive(item.to));
    if (link) return `${group.title} · ${link.label}`;
    // Halaman detail (mis. /drafts/12) tidak punya area di URL
    if (group.path && isActive(group.path)) return group.title;
  }

  return isActive('/profile') ? 'Profil' : 'Menu';
});

watch(() => route.fullPath, () => {
  isMobileNavOpen.value = false;
  openMobileGroup.value = null;
  syncBrowserBranding();
}, { immediate: true });

// Halaman di belakang laci menu tidak ikut ter-scroll
watch(isMobileNavOpen, (open) => {
  document.body.style.overflow = open ? 'hidden' : '';
});

const handleLogout = async () => {
  await logout();
  router.push('/login');
};

// Global AI Background Running State
const aiStatus = reactive({
  isRunning: false,
  runningInfo: null,
  currentModel: '',
  total2026: 0,
  unanalyzed2026: 0,
});
const aiRecentlyCompleted = ref(false);
let completedTimer = null;
let pollTimer = null;

const progressPercentage = computed(() => {
  const total = aiStatus.runningInfo?.total || 1;
  const processed = aiStatus.runningInfo?.processed || 0;
  return Math.min(100, Math.round((processed / total) * 100));
});

const checkAiStatus = async () => {
  // Status AI hanya untuk pengguna yang sudah login (API-nya butuh login)
  if (isStandalonePage.value || !user.value) return;
  try {
    const res = await axios.get('/api/program-submissions/ai-status');
    const data = res.data;
    const wasRunning = aiStatus.isRunning;
    aiStatus.isRunning = !!data.is_running;
    aiStatus.runningInfo = data.running_info || null;
    aiStatus.currentModel = data.current_model || '';
    aiStatus.total2026 = data.total_2026 || 0;
    aiStatus.unanalyzed2026 = data.unanalyzed_2026 || 0;

    // Detect transition from running to finished
    if (wasRunning && !aiStatus.isRunning) {
      aiRecentlyCompleted.value = true;
      if (completedTimer) clearTimeout(completedTimer);
      completedTimer = setTimeout(() => {
        aiRecentlyCompleted.value = false;
      }, 15000);
    }
  } catch (e) {
    // Ignore polling errors
  }
};

onMounted(() => {
  initTheme();
  if (!isStandalonePage.value) {
    checkAiStatus();
  }
  // Poll every 4 seconds for responsive background progress tracking
  pollTimer = setInterval(() => {
    if (!isStandalonePage.value) {
      checkAiStatus();
    }
  }, 4000);
});

// Daftar brand untuk menu dimuat setelah login
watch(user, (value) => {
  if (value) loadBrands();
}, { immediate: true });

onUnmounted(() => {
  if (pollTimer) clearInterval(pollTimer);
  if (completedTimer) clearTimeout(completedTimer);
});
</script>
