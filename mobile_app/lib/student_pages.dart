import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:geolocator/geolocator.dart';
import 'package:latlong2/latlong.dart';

import 'api_client.dart';
import 'osm_place_search.dart';

const String _defaultOpenStreetMapTileUrlTemplate =
    'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
const String _defaultOpenStreetMapGeocodingBaseUrl =
    'https://nominatim.openstreetmap.org';

const Color smGreen = Color(0xFF08765B);
const Color smInk = Color(0xFF162721);
const Color smMuted = Color(0xFF687771);


Future<bool> _showMealRatingDialog(
  BuildContext context, {
  required DateTime mealDate,
  required String mealType,
  int? existingRating,
  String? existingComment,
}) async {
  final commentController = TextEditingController(
    text: existingComment ?? '',
  );

  var selectedRating = existingRating ?? 0;
  var submittingRating = false;
  var dialogError = '';

  String mealLabel;
  switch (mealType) {
    case 'breakfast':
      mealLabel = 'Breakfast';
      break;
    case 'lunch':
      mealLabel = 'Lunch';
      break;
    case 'dinner':
      mealLabel = 'Dinner';
      break;
    default:
      mealLabel = 'Meal';
  }

  final dateLabel =
      '${_weekday(mealDate.weekday)}, ${mealDate.day} ${_month(mealDate.month)} ${mealDate.year}';

  final submitted = await showDialog<bool>(
    context: context,
    builder: (dialogContext) => StatefulBuilder(
      builder: (dialogContext, setDialogState) => AlertDialog(
        title: Text(
          existingRating == null
              ? 'Rate $mealLabel'
              : 'Update $mealLabel rating',
        ),
        content: SizedBox(
          width: double.maxFinite,
          child: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  dateLabel,
                  style: const TextStyle(
                    color: smMuted,
                    fontWeight: FontWeight.w600,
                  ),
                ),
                const SizedBox(height: 16),
                const Text(
                  'How was this meal?',
                  style: TextStyle(fontWeight: FontWeight.bold),
                ),
                const SizedBox(height: 10),
                Row(
                  children: List.generate(
                    5,
                    (index) {
                      final value = index + 1;
                      return Expanded(
                        child: Padding(
                          padding: const EdgeInsets.symmetric(horizontal: 3),
                          child: OutlinedButton(
                            style: OutlinedButton.styleFrom(
                              backgroundColor: selectedRating == value
                                  ? smGreen
                                  : Colors.white,
                              foregroundColor: selectedRating == value
                                  ? Colors.white
                                  : smInk,
                              padding: EdgeInsets.zero,
                            ),
                            onPressed: submittingRating
                                ? null
                                : () {
                                    setDialogState(() {
                                      selectedRating = value;
                                      dialogError = '';
                                    });
                                  },
                            child: Text('$value'),
                          ),
                        ),
                      );
                    },
                  ),
                ),
                const SizedBox(height: 6),
                const Text(
                  '1 = Very Bad     5 = Excellent',
                  style: TextStyle(color: smMuted, fontSize: 12),
                ),
                const SizedBox(height: 16),
                TextField(
                  controller: commentController,
                  maxLines: 3,
                  decoration: const InputDecoration(
                    labelText: 'Comment (optional)',
                    hintText: 'Share your feedback about this meal...',
                    border: OutlineInputBorder(),
                  ),
                ),
                if (dialogError.isNotEmpty) ...[
                  const SizedBox(height: 12),
                  Text(
                    dialogError,
                    style: const TextStyle(color: Colors.red),
                  ),
                ],
              ],
            ),
          ),
        ),
        actions: [
          TextButton(
            onPressed: submittingRating
                ? null
                : () => Navigator.of(dialogContext).pop(false),
            child: const Text('Cancel'),
          ),
          FilledButton(
            onPressed: submittingRating
                ? null
                : () async {
                    if (selectedRating == 0) {
                      setDialogState(() {
                        dialogError = 'Please select a rating from 1 to 5.';
                      });
                      return;
                    }

                    setDialogState(() {
                      submittingRating = true;
                      dialogError = '';
                    });

                    try {
                      final dateKey =
                          '${mealDate.year}-${mealDate.month.toString().padLeft(2, '0')}-${mealDate.day.toString().padLeft(2, '0')}';

                      await smartMessApi.post('/ratings', {
                        'meal_date': dateKey,
                        'meal_type': mealType,
                        'rating': selectedRating,
                        'comment': commentController.text.trim().isEmpty
                            ? null
                            : commentController.text.trim(),
                      });

                      if (!dialogContext.mounted) return;
                      Navigator.of(dialogContext).pop(true);
                    } catch (error) {
                      if (!dialogContext.mounted) return;
                      setDialogState(() {
                        submittingRating = false;
                        dialogError = error.toString();
                      });
                    }
                  },
            child: submittingRating
                ? const SizedBox(
                    height: 18,
                    width: 18,
                    child: CircularProgressIndicator(
                      strokeWidth: 2,
                      color: Colors.white,
                    ),
                  )
                : Text(existingRating == null ? 'Submit rating' : 'Update rating'),
          ),
        ],
      ),
    ),
  );

  commentController.dispose();
  return submitted == true;
}

class StudentShell extends StatefulWidget {
  final Map<String, dynamic> user;
  final Map<String, dynamic>? membership;
  final Future<void> Function(BuildContext context) onLogout;

  const StudentShell({
    super.key,
    required this.user,
    this.membership,
    required this.onLogout,
  });

  @override
  State<StudentShell> createState() => _StudentShellState();
}

class _StudentShellState extends State<StudentShell> {
  String page = 'Home';
  int tab = 0;

  final List<String> _pageHistory = [];
  final GlobalKey<ScaffoldState> _scaffoldKey = GlobalKey<ScaffoldState>();
  bool _drawerOpen = false;

  Map<String, dynamic>? _membership;

  @override
  void initState() {
    super.initState();
    _membership = widget.membership;
  }

  Future<void> _refreshMembership() async {
    try {
      final result = await smartMessApi.get('/me');

      final rawMembership = result['membership'];

      final newMembership = rawMembership is Map
          ? Map<String, dynamic>.from(rawMembership)
          : null;

      if (!mounted) return;

      setState(() {
        _membership = newMembership;
      });

      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text('Membership information refreshed.'),
        ),
      );
    } catch (error) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text('Refresh failed: $error')),
      );
    }
  }

  Widget content() => switch (page) {
        'Home' => StudentHomePage(
            user: widget.user,
            membership: _membership,
            onRefresh: _refreshMembership,
            onNavigate: _setPage,
          ),
        'Plan meals' => const MealPlanPage(),
        'Bills & expenses' => BillsPage(
            membership: _membership,
          ),
        'My rent' => RentPage(
            membership: _membership,
          ),
        'Cleaning duty' => CleaningDutyPage(
            membership: _membership,
          ),
        'Movement history' => const MovementHistoryPage(),
        'Notifications' => const NotificationsPage(),
        'Report a problem' => const ReportProblemPage(),
        'Profile' => const ProfilePage(),
        'Join a mess' => const JoinMessPage(),
        'Edit profile' => const EditProfilePage(),
        _ => StudentHomePage(
            user: widget.user,
            membership: _membership,
            onRefresh: _refreshMembership,
            onNavigate: _setPage,
          ),
      };

  int _tabForPage(String value) {
    return value == 'Home'
        ? 0
        : value == 'Plan meals'
            ? 1
            : value == 'Bills & expenses' || value == 'My rent'
                ? 2
                : 3;
  }

  void _setPage(String value) {
    setState(() {
      if (value == 'Home') {
        // Home is the root page. Selecting it clears the in-app back history.
        _pageHistory.clear();
      } else if (value != page) {
        _pageHistory.add(page);
      }

      page = value;
      tab = _tabForPage(value);
    });
  }

  void _goBackToPreviousPage() {
    if (_pageHistory.isEmpty) return;

    setState(() {
      page = _pageHistory.removeLast();
      tab = _tabForPage(page);
    });
  }

  void go(String value) {
    _scaffoldKey.currentState?.closeDrawer();
    _setPage(value);
  }

  @override
  Widget build(BuildContext context) {
    final name = widget.user['full_name']?.toString() ?? 'Student';
    final loginId = widget.user['login_id']?.toString() ?? 'Student';

    final messName = _membership?['mess_name']?.toString() ?? 'No active mess';

    return PopScope<Object?>(
      canPop: _pageHistory.isEmpty || _drawerOpen,
      onPopInvokedWithResult: (didPop, result) {
        if (didPop || _drawerOpen || _pageHistory.isEmpty) return;
        _goBackToPreviousPage();
      },
      child: Scaffold(
        key: _scaffoldKey,
        onDrawerChanged: (isOpened) {
          if (_drawerOpen != isOpened) {
            setState(() => _drawerOpen = isOpened);
          }
        },
        appBar: AppBar(
        leading: Builder(
          builder: (context) => IconButton(
            icon: const Icon(Icons.menu),
            onPressed: () => Scaffold.of(context).openDrawer(),
          ),
        ),
        title: Text(page == 'Home' ? 'Hello, $name' : page),
      ),
      drawer: Drawer(
        child: SafeArea(
          child: Column(
            children: [
              const SizedBox(height: 20),
              const CircleAvatar(
                radius: 30,
                backgroundColor: Color(0xFF0D352B),
                child: Text(
                  'SM',
                  style: TextStyle(
                    color: Colors.white,
                    fontSize: 20,
                    fontWeight: FontWeight.bold,
                  ),
                ),
              ),
              const SizedBox(height: 8),
              Text(
                name,
                style: const TextStyle(
                  fontWeight: FontWeight.bold,
                  fontSize: 17,
                ),
              ),
              Text(
                '$loginId · $messName',
                textAlign: TextAlign.center,
                style: const TextStyle(
                  color: smMuted,
                  fontSize: 12,
                ),
              ),
              const Divider(height: 28),
              Expanded(
                child: ListView(
                  children: [
                    _drawerItem('Home', Icons.home_outlined),
                    const _DrawerHeading('MEALS'),
                    _drawerItem('Plan meals', Icons.calendar_month_outlined),
                    const _DrawerHeading('MONEY'),
                    _drawerItem('Bills & expenses', Icons.receipt_long),
                    _drawerItem('My rent', Icons.payments_outlined),
                    const _DrawerHeading('MESS LIFE'),
                    _drawerItem(
                        'Cleaning duty', Icons.cleaning_services_outlined),
                    _drawerItem('Movement history', Icons.directions_walk),
                    _drawerItem(
                        'Report a problem', Icons.report_problem_outlined),
                    const _DrawerHeading('ACCOUNT'),
                    _drawerItem('Notifications', Icons.notifications_none),
                    _drawerItem('Profile', Icons.person_outline),
                    _drawerItem('Join a mess', Icons.group_add_outlined),
                  ],
                ),
              ),
              ListTile(
                leading: const Icon(Icons.logout),
                title: const Text('Log out'),
                onTap: () => widget.onLogout(context),
              ),
            ],
          ),
        ),
      ),
      body: SafeArea(child: content()),
      bottomNavigationBar: NavigationBar(
        selectedIndex: tab,
        onDestinationSelected: (i) {
          _setPage([
            'Home',
            'Plan meals',
            'Bills & expenses',
            'Profile',
          ][i]);
        },
        destinations: const [
          NavigationDestination(
            icon: Icon(Icons.home_outlined),
            selectedIcon: Icon(Icons.home),
            label: 'Home',
          ),
          NavigationDestination(
            icon: Icon(Icons.restaurant_menu),
            label: 'Meals',
          ),
          NavigationDestination(
            icon: Icon(Icons.receipt_long),
            label: 'Bills',
          ),
          NavigationDestination(
            icon: Icon(Icons.person_outline),
            label: 'Profile',
          ),
        ],
      ),
      ),
    );
  }

  Widget _drawerItem(String title, IconData icon) {
    return ListTile(
      leading: Icon(
        icon,
        color: page == title ? smGreen : smMuted,
      ),
      title: Text(
        title,
        style: TextStyle(
          fontWeight: page == title ? FontWeight.w700 : FontWeight.w500,
          color: page == title ? smGreen : smInk,
        ),
      ),
      selected: page == title,
      selectedTileColor: const Color(0xFFDDF1EA),
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(12),
      ),
      onTap: () => go(title),
    );
  }
}

class _DrawerHeading extends StatelessWidget {
  final String text;
  const _DrawerHeading(this.text);
  @override
  Widget build(BuildContext context) => Padding(
      padding: const EdgeInsets.fromLTRB(18, 12, 18, 4),
      child: Text(text,
          style: const TextStyle(
              fontSize: 11,
              fontWeight: FontWeight.w800,
              letterSpacing: 1.1,
              color: smMuted)));
}

class StudentHomePage extends StatefulWidget {
  final Map<String, dynamic> user;
  final Map<String, dynamic>? membership;
  final Future<void> Function() onRefresh;
  final ValueChanged<String> onNavigate;

  const StudentHomePage({
    super.key,
    required this.user,
    required this.membership,
    required this.onRefresh,
    required this.onNavigate,
  });

  @override
  State<StudentHomePage> createState() => _StudentHomePageState();
}

class _StudentHomePageState extends State<StudentHomePage> {
  bool loading = true;

  Map<String, dynamic> wallet = {};
  List<Map<String, dynamic>> expenses = [];
  List<Map<String, dynamic>> expensePayments = [];
  List<Map<String, dynamic>> rentPayments = [];
  List<Map<String, dynamic>> cleaningDuties = [];
  List<Map<String, dynamic>> mealPlans = [];
  List<Map<String, dynamic>> menus = [];
  List<Map<String, dynamic>> weeklyMenuTemplates = [];

  final Map<String, String> _requestErrors = {};

  @override
  void initState() {
    super.initState();
    _loadDashboard();
  }

  @override
  void didUpdateWidget(covariant StudentHomePage oldWidget) {
    super.didUpdateWidget(oldWidget);

    final oldMembershipId = oldWidget.membership?['id']?.toString();
    final newMembershipId = widget.membership?['id']?.toString();

    if (oldMembershipId != newMembershipId) {
      _loadDashboard();
    }
  }

  Future<Map<String, dynamic>?> _safeGet(String path) async {
    try {
      return await smartMessApi.get(path);
    } catch (error) {
      _requestErrors[path] = error.toString();
      return null;
    }
  }

  List<Map<String, dynamic>> _records(
    Map<String, dynamic>? response,
    String key,
  ) {
    final raw = response?[key];

    if (raw is! List) return [];

    return raw
        .whereType<Map>()
        .map((item) => Map<String, dynamic>.from(item))
        .toList();
  }

  Future<void> _loadDashboard() async {
    if (widget.membership == null) {
      if (mounted) {
        setState(() {
          loading = false;
          wallet = {};
          expenses = [];
          expensePayments = [];
          rentPayments = [];
          cleaningDuties = [];
          mealPlans = [];
          menus = [];
          weeklyMenuTemplates = [];
          _requestErrors.clear();
        });
      }
      return;
    }

    setState(() {
      loading = true;
      _requestErrors.clear();
    });

    final responses = await Future.wait<Map<String, dynamic>?>([
      _safeGet('/meal-wallet'),
      _safeGet('/expenses'),
      _safeGet('/expense-payments'),
      _safeGet('/rent-payments'),
      _safeGet('/cleaning-duties'),
      _safeGet('/meal-plans'),
      _safeGet('/menus'),
    ]);

    if (!mounted) return;

    final walletResponse = responses[0];
    final rawWallet = walletResponse?['wallet'];

    setState(() {
      wallet = rawWallet is Map
          ? Map<String, dynamic>.from(rawWallet)
          : {};
      expenses = _records(responses[1], 'expenses');
      expensePayments = _records(responses[2], 'payments');
      rentPayments = _records(responses[3], 'payments');
      cleaningDuties = _records(responses[4], 'duties');
      mealPlans = _records(responses[5], 'plans');
      menus = _records(responses[6], 'menus');
      weeklyMenuTemplates = _records(responses[6], 'weekly_templates');
      loading = false;
    });
  }

  Future<void> _refreshAll() async {
    await widget.onRefresh();
    await _loadDashboard();
  }

  double _number(dynamic value) {
    return double.tryParse(value?.toString() ?? '') ?? 0;
  }

  String _money(dynamic value) => '৳${_number(value).toStringAsFixed(2)}';

  String get _currentMonth {
    final now = DateTime.now();
    return '${now.year}-${now.month.toString().padLeft(2, '0')}';
  }

  double get _mealBalance => _number(wallet['available_balance']);

  List<Map<String, dynamic>> get _currentMonthExpenses {
    return expenses
        .where((expense) => expense['bill_month'] == _currentMonth)
        .toList();
  }

  List<Map<String, dynamic>> get _currentMonthExpensePayments {
    return expensePayments
        .where((payment) => payment['bill_month'] == _currentMonth)
        .toList();
  }

  double get _sharedBillTotal {
    return _currentMonthExpenses.fold<double>(
      0,
      (total, expense) => total + _number(expense['my_share']),
    );
  }

  double get _sharedBillPaid {
    return _currentMonthExpensePayments
        .where((payment) =>
            payment['status']?.toString().toLowerCase() == 'approved')
        .fold<double>(
          0,
          (total, payment) => total + _number(payment['amount']),
        );
  }

  double get _sharedBillDue {
    final remaining = _sharedBillTotal - _sharedBillPaid;
    return remaining > 0 ? remaining : 0;
  }

  bool get _sharedBillPending {
    return _currentMonthExpensePayments.any(
      (payment) =>
          payment['status']?.toString().toLowerCase() == 'submitted',
    );
  }

  double get _monthlyRent {
    return _number(widget.membership?['monthly_rent']);
  }

  bool get _rentPaid {
    return rentPayments.any(
      (payment) =>
          payment['bill_month'] == _currentMonth &&
          payment['status']?.toString().toLowerCase() == 'approved',
    );
  }

  bool get _rentPending {
    return rentPayments.any(
      (payment) =>
          payment['bill_month'] == _currentMonth &&
          payment['status']?.toString().toLowerCase() == 'submitted',
    );
  }

  String _dateKey(dynamic value) {
    final raw = value?.toString() ?? '';
    return raw.length >= 10 ? raw.substring(0, 10) : '';
  }


  Map<String, dynamic>? get _todayMealPlan {
    final today = _dateKey(DateTime.now().toIso8601String());
    for (final plan in mealPlans) {
      if (_dateKey(plan['plan_date']) == today) return plan;
    }
    return null;
  }

  Map<String, dynamic>? get _todayMenu {
    final today = _dateKey(DateTime.now().toIso8601String());

    for (final menu in menus) {
      if (_dateKey(menu['menu_date']) == today) return menu;
    }

    // Weekly templates use Sunday=0 through Saturday=6.
    final weekday = DateTime.now().weekday % 7;
    for (final template in weeklyMenuTemplates) {
      if (int.tryParse(template['weekday']?.toString() ?? '') == weekday) {
        return template;
      }
    }

    return null;
  }

  String _todayMenuItem(String mealType) {
    final item = _todayMenu?[mealType]?.toString().trim() ?? '';
    if (item.isNotEmpty) return item;
    if (_requestErrors.containsKey('/menus')) return 'Menu unavailable';
    return 'Not published yet';
  }

  bool _mealIsOn(Map<String, dynamic>? plan, String mealType) {
    final value = plan?[mealType];
    return value == true ||
        value?.toString() == '1' ||
        value?.toString().toLowerCase() == 'true';
  }

  Future<void> _rateTodayMeal(String mealType) async {
    final plan = _todayMealPlan;
    if (plan == null || !_mealIsOn(plan, mealType)) return;

    final existingRating = int.tryParse(
      plan['${mealType}_rating']?.toString() ?? '',
    );
    final submitted = await _showMealRatingDialog(
      context,
      mealDate: DateTime.now(),
      mealType: mealType,
      existingRating: existingRating,
      existingComment: plan['${mealType}_rating_comment']?.toString(),
    );

    if (submitted && mounted) {
      await _loadDashboard();
      if (!mounted) return;
      _snack(
        context,
        existingRating == null
            ? 'Thanks for rating this meal.'
            : 'Your rating has been updated.',
      );
    }
  }

  Future<void> _showTodayMealDetails() async {
    if (_requestErrors.containsKey('/meal-plans')) {
      _snack(context, 'Could not load today’s meal plan. Pull down to retry.');
      return;
    }

    final plan = _todayMealPlan;
    if (plan == null) {
      widget.onNavigate('Plan meals');
      return;
    }

    const mealTypes = ['breakfast', 'lunch', 'dinner'];
    final servedMeals = mealTypes.where((mealType) {
      final status = plan['${mealType}_reservation_status']
          ?.toString()
          .toLowerCase();
      return _mealIsOn(plan, mealType) && status == 'charged';
    }).toList();

    // When only one meal has been confirmed as served, take the student
    // straight to its rating form instead of making them navigate another list.
    if (servedMeals.length == 1) {
      await _rateTodayMeal(servedMeals.first);
      return;
    }

    final mealToRate = await showModalBottomSheet<String>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (sheetContext) {
        return SafeArea(
          child: Padding(
            padding: const EdgeInsets.fromLTRB(20, 8, 20, 24),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const Text(
                  "Today's meals",
                  style: TextStyle(fontSize: 20, fontWeight: FontWeight.bold),
                ),
                const SizedBox(height: 6),
                const Text(
                  'Rate a meal after your manager confirms it was served.',
                  style: TextStyle(color: smMuted),
                ),
                const SizedBox(height: 14),
                for (var index = 0; index < mealTypes.length; index++) ...[
                  Builder(
                    builder: (context) {
                      final mealType = mealTypes[index];
                      final isOn = _mealIsOn(plan, mealType);
                      final status = plan['${mealType}_reservation_status']
                          ?.toString()
                          .toLowerCase();
                      final wasServed = status == 'charged';
                      final rating = int.tryParse(
                        plan['${mealType}_rating']?.toString() ?? '',
                      );
                      final label = mealType[0].toUpperCase() +
                          mealType.substring(1);

                      return SizedBox(
                        width: double.infinity,
                        child: Card(
                          margin: EdgeInsets.zero,
                          child: Padding(
                            padding: const EdgeInsets.all(14),
                            child: Column(
                              mainAxisSize: MainAxisSize.min,
                              crossAxisAlignment: CrossAxisAlignment.stretch,
                              children: [
                                Text(
                                  label,
                                  style: const TextStyle(
                                    fontWeight: FontWeight.bold,
                                  ),
                                ),
                                const SizedBox(height: 4),
                                Text(
                                  _todayMenuItem(mealType),
                                  softWrap: true,
                                  style: const TextStyle(
                                    color: smMuted,
                                    fontSize: 13,
                                  ),
                                ),
                                const SizedBox(height: 6),
                                Text(
                                  !isOn
                                      ? 'OFF · Not reserved'
                                      : wasServed
                                          ? rating == null
                                              ? 'Served · Rating not submitted'
                                              : 'Served · Your rating: $rating/5'
                                          : 'ON · Waiting for serving confirmation',
                                  softWrap: true,
                                  style: const TextStyle(
                                    color: smMuted,
                                    fontSize: 12,
                                  ),
                                ),
                                const SizedBox(height: 10),
                                if (wasServed)
                                  Align(
                                    alignment: Alignment.centerRight,
                                    child: OutlinedButton(
                                      onPressed: () => Navigator.of(sheetContext)
                                          .pop(mealType),
                                      child: Text(
                                        rating == null ? 'Rate' : 'Edit rating',
                                      ),
                                    ),
                                  )
                                else
                                  const Align(
                                    alignment: Alignment.centerLeft,
                                    child: StatusPill(
                                      'Not served',
                                      color: Color(0xFFE8EFEC),
                                    ),
                                  ),
                              ],
                            ),
                          ),
                        ),
                      );
                    },
                  ),
                  if (index < mealTypes.length - 1)
                    const SizedBox(height: 8),
                ],
              ],
            ),
          ),
        );
      },
    );

    if (!mounted || mealToRate == null) return;
    await _rateTodayMeal(mealToRate);
  }

  Map<String, dynamic>? get _nextCleaningDuty {
    final membershipId = widget.membership?['id']?.toString();
    if (membershipId == null) return null;

    final today = _dateKey(DateTime.now().toIso8601String());
    final upcoming = cleaningDuties.where((duty) {
      final assignedMembershipId = duty['membership_id']?.toString();
      final dutyDate = _dateKey(duty['duty_date']);

      return assignedMembershipId == membershipId &&
          dutyDate.isNotEmpty &&
          dutyDate.compareTo(today) >= 0;
    }).toList()
      ..sort(
        (a, b) => _dateKey(a['duty_date']).compareTo(
          _dateKey(b['duty_date']),
        ),
      );

    return upcoming.isEmpty ? null : upcoming.first;
  }

  String _formatDutyDate(dynamic value) {
    final date = DateTime.tryParse(_dateKey(value));
    if (date == null) return 'Date unavailable';

    const weekdays = [
      'Monday',
      'Tuesday',
      'Wednesday',
      'Thursday',
      'Friday',
      'Saturday',
      'Sunday',
    ];
    const months = [
      'January',
      'February',
      'March',
      'April',
      'May',
      'June',
      'July',
      'August',
      'September',
      'October',
      'November',
      'December',
    ];

    return '${weekdays[date.weekday - 1]}, ${date.day} ${months[date.month - 1]} ${date.year}';
  }

  Color get _paidColor => const Color(0xFFDDF2E8);
  Color get _pendingColor => const Color(0xFFFFEBCB);
  Color get _neutralColor => const Color(0xFFE8EFEC);

  @override
  Widget build(BuildContext context) {
    final name = widget.user['full_name']?.toString() ?? 'Student';
    final loginId = widget.user['login_id']?.toString() ?? '';
    final hasMess = widget.membership != null;

    final messName =
        widget.membership?['mess_name']?.toString() ?? 'No mess joined yet';
    final messCode =
        widget.membership?['mess_code']?.toString() ?? 'Not assigned';

    final walletUnavailable = _requestErrors.containsKey('/meal-wallet');
    final billsUnavailable = _requestErrors.containsKey('/expenses') ||
        _requestErrors.containsKey('/expense-payments');
    final rentUnavailable = _requestErrors.containsKey('/rent-payments');
    final cleaningUnavailable =
        _requestErrors.containsKey('/cleaning-duties');

    final sharedStatus = billsUnavailable
        ? 'Unavailable'
        : _sharedBillTotal <= 0
            ? 'No bills yet'
            : _sharedBillDue <= 0
                ? 'Paid'
                : _sharedBillPending
                    ? 'Pending approval'
                    : 'Pay now';

    final sharedStatusColor = billsUnavailable
        ? _neutralColor
        : _sharedBillTotal > 0 && _sharedBillDue <= 0
            ? _paidColor
            : _pendingColor;

    final rentStatus = rentUnavailable
        ? 'Unavailable'
        : _monthlyRent <= 0
            ? 'Not assigned'
            : _rentPaid
                ? 'Paid'
                : _rentPending
                    ? 'Pending approval'
                    : 'Pay now';

    final rentStatusColor = _rentPaid ? _paidColor : _pendingColor;

    final nextDuty = _nextCleaningDuty;
    final dutyName = nextDuty?['duty_name']?.toString().trim() ?? '';
    final dutyScope = nextDuty?['scope_label']?.toString() ?? 'Whole mess';

    return RefreshIndicator(
      color: smGreen,
      onRefresh: _loadDashboard,
      child: ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.all(18),
        children: [
          Text(
            'Welcome, $name',
            style: const TextStyle(
              fontSize: 23,
              fontWeight: FontWeight.bold,
              color: smInk,
            ),
          ),
          const SizedBox(height: 5),
          Text(
            'Student ID: $loginId',
            style: const TextStyle(color: smMuted),
          ),
          const SizedBox(height: 18),
          InfoCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text(
                  'My Mess',
                  style: TextStyle(
                    fontWeight: FontWeight.bold,
                    fontSize: 17,
                  ),
                ),
                const SizedBox(height: 10),
                Text(
                  messName,
                  style: const TextStyle(
                    fontSize: 20,
                    fontWeight: FontWeight.bold,
                  ),
                ),
                Text(
                  'Mess ID: $messCode',
                  style: const TextStyle(color: smMuted),
                ),
                const SizedBox(height: 10),
                StatusPill(
                  hasMess ? 'Active Member' : 'Not Joined',
                  color: hasMess ? _paidColor : _pendingColor,
                ),
              ],
            ),
          ),
          const SizedBox(height: 14),
          if (hasMess) ...[
            _TodayMealDashboardCard(
              loading: loading,
              hasPlan: _todayMealPlan != null,
              breakfastMenu: _todayMenuItem('breakfast'),
              lunchMenu: _todayMenuItem('lunch'),
              dinnerMenu: _todayMenuItem('dinner'),
              breakfastOn: _mealIsOn(_todayMealPlan, 'breakfast'),
              lunchOn: _mealIsOn(_todayMealPlan, 'lunch'),
              dinnerOn: _mealIsOn(_todayMealPlan, 'dinner'),
              onTap: _showTodayMealDetails,
            ),
            const SizedBox(height: 12),
            _DashboardActionCard(
              icon: Icons.account_balance_wallet_outlined,
              title: 'Meal balance',
              value: loading
                  ? 'Loading...'
                  : walletUnavailable
                      ? 'Unavailable'
                      : _money(_mealBalance),
              description: walletUnavailable
                  ? 'Could not load the meal wallet. Pull down to retry.'
                  : 'Available balance for your upcoming meal reservations.',
              status: 'Meal wallet',
              statusColor: _paidColor,
              actionLabel: 'Open meal plan',
              onTap: () => widget.onNavigate('Plan meals'),
            ),
            const SizedBox(height: 12),
            _DashboardActionCard(
              icon: Icons.receipt_long_outlined,
              title: 'Shared bills · $_currentMonth',
              value: loading
                  ? 'Loading...'
                  : billsUnavailable
                      ? 'Unavailable'
                      : 'Your share: ${_money(_sharedBillTotal)}',
              description: loading || billsUnavailable
                  ? 'Pull down to refresh the current month summary.'
                  : 'Paid: ${_money(_sharedBillPaid)}  ·  Due: ${_money(_sharedBillDue)}',
              status: loading ? 'Loading' : sharedStatus,
              statusColor: loading ? _neutralColor : sharedStatusColor,
              actionLabel: billsUnavailable
                  ? 'Open bills'
                  : sharedStatus == 'Pay now'
                      ? 'Pay ${_money(_sharedBillDue)}'
                      : sharedStatus == 'Paid'
                          ? 'View paid bills'
                          : sharedStatus == 'Pending approval'
                              ? 'View payment'
                              : 'View bills',
              onTap: () => widget.onNavigate('Bills & expenses'),
            ),
            const SizedBox(height: 12),
            _DashboardActionCard(
              icon: Icons.payments_outlined,
              title: 'Monthly rent · $_currentMonth',
              value: _money(_monthlyRent),
              description: rentUnavailable
                  ? 'Could not load this month’s rent payment status. Pull down to retry.'
                  : _monthlyRent <= 0
                      ? 'Your manager has not assigned a monthly rent yet.'
                      : _rentPaid
                          ? 'Your rent payment has been approved for this month.'
                          : _rentPending
                              ? 'Your rent payment is waiting for manager approval.'
                              : 'Your rent payment has not been submitted yet.',
              status: loading ? 'Loading' : rentStatus,
              statusColor: loading ? _neutralColor : rentStatusColor,
              actionLabel: rentUnavailable
                  ? 'Open rent'
                  : _rentPaid
                      ? 'View paid rent'
                      : _rentPending
                          ? 'View payment'
                          : _monthlyRent > 0
                              ? 'Pay rent'
                              : 'View rent',
              onTap: () => widget.onNavigate('My rent'),
            ),
            const SizedBox(height: 12),
            _DashboardActionCard(
              icon: Icons.cleaning_services_outlined,
              title: 'Upcoming cleaning',
              value: loading
                  ? 'Loading...'
                  : cleaningUnavailable
                      ? 'Unavailable'
                      : nextDuty == null
                          ? 'No upcoming duty'
                          : dutyName.isEmpty
                              ? 'Cleaning duty'
                              : dutyName,
              description: cleaningUnavailable
                  ? 'Could not load your cleaning schedule. Pull down to retry.'
                  : nextDuty == null
                      ? 'No upcoming cleaning duty has been assigned to you.'
                      : '${_formatDutyDate(nextDuty['duty_date'])} · $dutyScope',
              status: loading
                  ? 'Loading'
                  : cleaningUnavailable
                      ? 'Unavailable'
                      : nextDuty == null
                          ? 'No duty'
                          : 'Assigned',
              statusColor: nextDuty == null ? _neutralColor : _paidColor,
              actionLabel: 'Open cleaning schedule',
              onTap: () => widget.onNavigate('Cleaning duty'),
            ),
            const SizedBox(height: 14),
            OutlinedButton.icon(
              onPressed: loading ? null : _refreshAll,
              icon: const Icon(Icons.refresh),
              label: const Text('Refresh dashboard'),
            ),
          ] else ...[
            const InfoCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    'You have not joined a mess yet.',
                    style: TextStyle(
                      fontWeight: FontWeight.bold,
                      fontSize: 17,
                    ),
                  ),
                  SizedBox(height: 8),
                  Text(
                    'Use the Join a mess option to find your mess using its unique Mess ID.',
                    style: TextStyle(color: smMuted),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 14),
            FilledButton.icon(
              onPressed: () => widget.onNavigate('Join a mess'),
              icon: const Icon(Icons.group_add),
              label: const Text('Join a mess'),
            ),
            const SizedBox(height: 10),
            OutlinedButton.icon(
              onPressed: _refreshAll,
              icon: const Icon(Icons.refresh),
              label: const Text('Refresh membership status'),
            ),
          ],
        ],
      ),
    );
  }
}

class _TodayMealDashboardCard extends StatelessWidget {
  final bool loading;
  final bool hasPlan;
  final String breakfastMenu;
  final String lunchMenu;
  final String dinnerMenu;
  final bool breakfastOn;
  final bool lunchOn;
  final bool dinnerOn;
  final VoidCallback onTap;

  const _TodayMealDashboardCard({
    required this.loading,
    required this.hasPlan,
    required this.breakfastMenu,
    required this.lunchMenu,
    required this.dinnerMenu,
    required this.breakfastOn,
    required this.lunchOn,
    required this.dinnerOn,
    required this.onTap,
  });

  Widget _mealRow(String label, String menuItem, bool isOn) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 6),
      child: Row(
        children: [
          Expanded(
            child: Text(
              '$label – $menuItem',
              style: const TextStyle(
                color: smInk,
                fontWeight: FontWeight.w600,
                fontSize: 13,
              ),
            ),
          ),
          StatusPill(
            isOn ? 'ON' : 'OFF',
            color: isOn
                ? const Color(0xFFDDF2E8)
                : const Color(0xFFE8EFEC),
          ),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Card(
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(18),
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Container(
                    width: 42,
                    height: 42,
                    decoration: BoxDecoration(
                      color: const Color(0xFFEAF5EF),
                      borderRadius: BorderRadius.circular(13),
                    ),
                    child: const Icon(
                      Icons.restaurant_menu_outlined,
                      color: smGreen,
                    ),
                  ),
                  const SizedBox(width: 12),
                  const Expanded(
                    child: Text(
                      "Today's Meal",
                      style: TextStyle(
                        fontWeight: FontWeight.bold,
                        fontSize: 16,
                      ),
                    ),
                  ),
                  const Icon(Icons.chevron_right, color: smMuted),
                ],
              ),
              const SizedBox(height: 10),
              _mealRow(
                'Breakfast',
                loading ? 'Loading...' : breakfastMenu,
                breakfastOn,
              ),
              const Divider(height: 1),
              _mealRow(
                'Lunch',
                loading ? 'Loading...' : lunchMenu,
                lunchOn,
              ),
              const Divider(height: 1),
              _mealRow(
                'Dinner',
                loading ? 'Loading...' : dinnerMenu,
                dinnerOn,
              ),
              const SizedBox(height: 8),
              Text(
                loading
                    ? 'Loading today’s meal plan...'
                    : hasPlan
                        ? 'Tap to view meal details and rate meals you selected after they are confirmed as served.'
                        : 'No meal plan saved for today. Tap to view today’s menu.',
                style: const TextStyle(
                  color: smMuted,
                  fontSize: 12,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _DashboardActionCard extends StatelessWidget {
  final IconData icon;
  final String title;
  final String value;
  final String description;
  final String status;
  final Color statusColor;
  final String actionLabel;
  final VoidCallback onTap;

  const _DashboardActionCard({
    required this.icon,
    required this.title,
    required this.value,
    required this.description,
    required this.status,
    required this.statusColor,
    required this.actionLabel,
    required this.onTap,
  });

  @override
  Widget build(BuildContext context) {
    return Card(
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(18),
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Container(
                width: 44,
                height: 44,
                decoration: BoxDecoration(
                  color: const Color(0xFFEAF5EF),
                  borderRadius: BorderRadius.circular(13),
                ),
                child: Icon(icon, color: smGreen, size: 23),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        Expanded(
                          child: Text(
                            title,
                            style: const TextStyle(
                              fontWeight: FontWeight.bold,
                              fontSize: 15,
                            ),
                          ),
                        ),
                        const SizedBox(width: 6),
                        StatusPill(status, color: statusColor),
                      ],
                    ),
                    const SizedBox(height: 8),
                    Text(
                      value,
                      style: const TextStyle(
                        color: smInk,
                        fontSize: 20,
                        fontWeight: FontWeight.bold,
                      ),
                    ),
                    const SizedBox(height: 4),
                    Text(
                      description,
                      style: const TextStyle(
                        color: smMuted,
                        fontSize: 12,
                      ),
                    ),
                    const SizedBox(height: 9),
                    Text(
                      actionLabel,
                      style: const TextStyle(
                        color: smGreen,
                        fontWeight: FontWeight.bold,
                        fontSize: 13,
                      ),
                    ),
                  ],
                ),
              ),
              const Padding(
                padding: EdgeInsets.only(top: 2, left: 4),
                child: Icon(
                  Icons.chevron_right,
                  color: smMuted,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class JoinMessPage extends StatefulWidget {
  const JoinMessPage({super.key});

  @override
  State<JoinMessPage> createState() => _JoinMessPageState();
}

class _JoinMessPageState extends State<JoinMessPage> {
  final id = TextEditingController();
  final search = TextEditingController();

  List<Map<String, dynamic>> availableMesses = [];
  Map<String, dynamic>? mess;

  bool loadingMesses = true;
  bool checking = false;
  bool sending = false;
  bool sent = false;
  bool nearbyMode = false;

  double radiusKm = 5;
  double? nearbyLatitude;
  double? nearbyLongitude;
  String? nearbyLocationLabel;

  String? listErrorMessage;
  String? listEmptyMessage;
  String? errorMessage;

  @override
  void initState() {
    super.initState();
    _loadAvailableMesses();
  }

  @override
  void dispose() {
    id.dispose();
    search.dispose();
    super.dispose();
  }

  Future<void> _loadAvailableMesses() async {
    setState(() {
      loadingMesses = true;
      listErrorMessage = null;
      listEmptyMessage = null;
    });

    try {
      final result = await smartMessApi.get('/messes');
      final rawMesses = result['messes'];

      if (rawMesses is! List) {
        throw const FormatException('Invalid mess directory response.');
      }

      if (!mounted) return;

      setState(() {
        availableMesses = rawMesses
            .whereType<Map>()
            .map((item) => Map<String, dynamic>.from(item))
            .toList();
        loadingMesses = false;
      });
    } catch (error) {
      if (!mounted) return;

      setState(() {
        listErrorMessage = error.toString();
        loadingMesses = false;
      });
    }
  }

  Future<void> _loadNearbyMesses({bool refreshLocation = true}) async {
    setState(() {
      nearbyMode = true;
      loadingMesses = true;
      listErrorMessage = null;
      listEmptyMessage = null;
    });

    try {
      if (refreshLocation || nearbyLatitude == null || nearbyLongitude == null) {
        final serviceEnabled = await Geolocator.isLocationServiceEnabled();
        if (!serviceEnabled) {
          throw Exception(
            'Location services are turned off. Enable them or use Search all.',
          );
        }

        var permission = await Geolocator.checkPermission();
        if (permission == LocationPermission.denied) {
          permission = await Geolocator.requestPermission();
        }
        if (permission == LocationPermission.denied) {
          throw Exception(
            'Location permission was denied. You can still search by area or Mess ID.',
          );
        }
        if (permission == LocationPermission.deniedForever) {
          throw Exception(
            'Location permission is permanently denied. Enable it in app settings to use Nearby search.',
          );
        }

        final position = await Geolocator.getCurrentPosition(
          locationSettings: const LocationSettings(
            accuracy: LocationAccuracy.high,
            timeLimit: Duration(seconds: 15),
          ),
        );
        nearbyLatitude = position.latitude;
        nearbyLongitude = position.longitude;
        nearbyLocationLabel = 'Current device location';
      }

      final result = await smartMessApi.post(
        '/messes/nearby',
        {
          'latitude': nearbyLatitude,
          'longitude': nearbyLongitude,
          'radius_km': radiusKm,
        },
      );
      final rawMesses = result['messes'];

      if (rawMesses is! List) {
        throw const FormatException('Invalid nearby mess search response.');
      }

      if (!mounted) return;

      final messes = rawMesses
          .whereType<Map>()
          .map((item) => Map<String, dynamic>.from(item))
          .toList();
      final hasLocatedMesses = result['has_located_available_messes'] == true;

      setState(() {
        availableMesses = messes;
        listEmptyMessage = messes.isNotEmpty
            ? null
            : hasLocatedMesses
                ? 'No available messes found within ${radiusKm.toStringAsFixed(0)} km. Try a wider radius or search by area.'
                : 'No available mess has saved location coordinates yet. Ask mess managers to add their location in the Manager Portal.';
        loadingMesses = false;
      });
    } catch (error) {
      if (!mounted) return;

      setState(() {
        listErrorMessage = error.toString().replaceFirst('Exception: ', '');
        loadingMesses = false;
      });
    }
  }

  Future<void> _refreshMesses() {
    return nearbyMode
        ? _loadNearbyMesses(refreshLocation: false)
        : _loadAvailableMesses();
  }

  Future<void> _chooseNearbyLocation() async {
    Map<String, dynamic> mapConfig = const {};
    try {
      mapConfig = await smartMessApi.get('/maps/config');
    } catch (_) {
      // Keep the default OpenStreetMap services available if remote
      // configuration cannot be reached temporarily.
    }
    if (!mounted) return;

    final tileUrlTemplate =
        mapConfig['osm_tile_url_template']?.toString().trim();
    final geocodingBaseUrl =
        mapConfig['osm_geocoding_base_url']?.toString().trim();

    final initialPosition = nearbyLatitude != null && nearbyLongitude != null
        ? LatLng(nearbyLatitude!, nearbyLongitude!)
        : const LatLng(23.8103, 90.4125);

    final selected = await showDialog<_MapLocationSelection>(
      context: context,
      barrierDismissible: false,
      builder: (context) => _NearbyMessMapPickerDialog(
        initialPosition: initialPosition,
        messes: availableMesses,
        tileUrlTemplate: tileUrlTemplate == null || tileUrlTemplate.isEmpty
            ? _defaultOpenStreetMapTileUrlTemplate
            : tileUrlTemplate,
        geocodingBaseUrl:
            geocodingBaseUrl == null || geocodingBaseUrl.isEmpty
                ? _defaultOpenStreetMapGeocodingBaseUrl
                : geocodingBaseUrl,
        onJoinMess: (selectedMess) async {
          _selectMess(selectedMess);
          return _sendJoinRequest(showSnackBar: false);
        },
      ),
    );

    if (selected == null || !mounted) return;

    setState(() {
      nearbyLatitude = selected.position.latitude;
      nearbyLongitude = selected.position.longitude;
      nearbyLocationLabel = selected.address?.trim().isNotEmpty == true
          ? selected.address
          : 'Selected map location';
      nearbyMode = true;
    });

    await _loadNearbyMesses(refreshLocation: false);
  }

  Future<void> _checkMess() async {
    final code = id.text.trim();

    if (code.isEmpty) {
      setState(() {
        errorMessage = 'Please enter a Mess ID.';
        mess = null;
      });
      return;
    }

    setState(() {
      checking = true;
      errorMessage = null;
      mess = null;
      sent = false;
    });

    try {
      final result = await smartMessApi.get(
        '/messes/${Uri.encodeComponent(code)}',
      );

      final rawMess = result['mess'];

      if (rawMess is! Map) {
        throw const FormatException('Invalid mess information.');
      }

      if (!mounted) return;

      setState(() {
        mess = Map<String, dynamic>.from(rawMess);
      });
    } catch (error) {
      if (!mounted) return;

      setState(() {
        errorMessage = 'Could not find mess: $error';
        mess = null;
      });
    } finally {
      if (mounted) {
        setState(() => checking = false);
      }
    }
  }

  void _selectMess(Map<String, dynamic> selected) {
    setState(() {
      mess = selected;
      id.text = selected['mess_code']?.toString() ?? '';
      errorMessage = null;
      sent = false;
    });
  }

  Future<String?> _sendJoinRequest({bool showSnackBar = true}) async {
    if (mess == null) return 'Select a mess first.';

    setState(() {
      sending = true;
      errorMessage = null;
    });

    try {
      await smartMessApi.post(
        '/messes/join',
        {'mess_code': mess!['mess_code']},
      );

      if (!mounted) return null;

      setState(() {
        sent = true;
      });

      if (showSnackBar) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('Join request sent successfully!')),
        );
      }
      return null;
    } catch (error) {
      if (!mounted) return error.toString();

      final message = error.toString().replaceFirst('Exception: ', '');
      setState(() {
        errorMessage = 'Could not send request: $message';
      });
      return message;
    } finally {
      if (mounted) {
        setState(() => sending = false);
      }
    }
  }

  Widget _messCard(Map<String, dynamic> item) {
    final name = item['name']?.toString() ?? 'Unnamed mess';
    final code = item['mess_code']?.toString() ?? '';
    final address = item['address']?.toString().trim() ?? '';
    final members = int.tryParse(item['active_members']?.toString() ?? '') ?? 0;
    final capacity = int.tryParse(item['capacity']?.toString() ?? '') ?? 0;
    final isSelected = mess?['mess_code']?.toString() == code;
    final distanceKm = double.tryParse(item['distance_km']?.toString() ?? '');

    return Card(
      margin: const EdgeInsets.only(bottom: 10),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: () => _selectMess(item),
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  const CircleAvatar(
                    backgroundColor: Color(0xFFDDF2E8),
                    child: Icon(Icons.home_work_outlined, color: smGreen),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Text(
                      name,
                      style: const TextStyle(
                        fontSize: 16,
                        fontWeight: FontWeight.bold,
                      ),
                    ),
                  ),
                  if (isSelected)
                    const Icon(Icons.check_circle, color: smGreen)
                  else
                    const Icon(Icons.chevron_right, color: smMuted),
                ],
              ),
              const SizedBox(height: 10),
              MenuLine('Mess ID', code),
              MenuLine('Members', '$members / $capacity'),
              if (address.isNotEmpty) MenuLine('Location', address),
              if (distanceKm != null)
                MenuLine(
                  'Distance',
                  distanceKm < 1
                      ? '${(distanceKm * 1000).round()} m away'
                      : '${distanceKm.toStringAsFixed(1)} km away',
                ),
              const SizedBox(height: 5),
              Text(
                '${(capacity - members).clamp(0, capacity)} spots available',
                style: const TextStyle(
                  color: smGreen,
                  fontWeight: FontWeight.w600,
                  fontSize: 12,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final messName = mess?['name']?.toString() ?? '';
    final messCode = mess?['mess_code']?.toString() ?? '';
    final address = mess?['address']?.toString() ?? 'Not provided';
    final activeMembers = mess?['active_members'] ?? 0;
    final capacity = mess?['capacity'] ?? 0;

    final query = search.text.trim().toLowerCase();
    final filteredMesses = availableMesses.where((item) {
      final searchable = [
        item['name'],
        item['mess_code'],
        item['address'],
      ].whereType<Object>().join(' ').toLowerCase();
      return searchable.contains(query);
    }).toList();

    return RefreshIndicator(
      onRefresh: _refreshMesses,
      child: ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.all(18),
        children: [
          const Text(
            'Find a mess that suits you. Select one to view its details and request to join.',
            style: TextStyle(color: smMuted),
          ),
          const SizedBox(height: 18),
          const Text(
            'Available messes',
            style: TextStyle(fontSize: 18, fontWeight: FontWeight.bold),
          ),
          const SizedBox(height: 10),
          TextField(
            controller: search,
            onChanged: (_) => setState(() {}),
            decoration: InputDecoration(
              hintText: 'Search by mess name, location or ID',
              prefixIcon: const Icon(Icons.search),
              suffixIcon: search.text.isEmpty
                  ? null
                  : IconButton(
                      onPressed: () {
                        search.clear();
                        setState(() {});
                      },
                      icon: const Icon(Icons.clear),
                    ),
              border: const OutlineInputBorder(),
            ),
          ),
          const SizedBox(height: 12),
          Wrap(
            spacing: 8,
            children: [
              ChoiceChip(
                label: const Text('Search all'),
                selected: !nearbyMode,
                onSelected: (selected) {
                  if (!selected || !nearbyMode) return;
                  setState(() {
                    nearbyMode = false;
                    nearbyLatitude = null;
                    nearbyLongitude = null;
                    nearbyLocationLabel = null;
                  });
                  _loadAvailableMesses();
                },
              ),
              ChoiceChip(
                label: const Text('Nearby'),
                avatar: const Icon(Icons.my_location, size: 17),
                selected: nearbyMode,
                onSelected: (selected) {
                  if (!selected || nearbyMode) return;
                  setState(() => nearbyMode = true);
                  _loadNearbyMesses();
                },
              ),
            ],
          ),
          if (nearbyMode) ...[
            const SizedBox(height: 8),
            Align(
              alignment: Alignment.centerLeft,
              child: OutlinedButton.icon(
                onPressed: _chooseNearbyLocation,
                icon: const Icon(Icons.map_outlined),
                label: const Text('Choose area on map'),
              ),
            ),
            if (nearbyLocationLabel != null) ...[
              const SizedBox(height: 2),
              Text(
                'Searching around: $nearbyLocationLabel',
                style: const TextStyle(color: smMuted, fontSize: 12),
              ),
            ],
            const SizedBox(height: 8),
            Row(
              children: [
                const Expanded(
                  child: Text(
                    'Search radius',
                    style: TextStyle(fontWeight: FontWeight.w600),
                  ),
                ),
                SizedBox(
                  width: 130,
                  child: DropdownButtonFormField<double>(
                    initialValue: radiusKm,
                    decoration: const InputDecoration(
                      isDense: true,
                      border: OutlineInputBorder(),
                    ),
                    items: const [2.0, 5.0, 10.0, 20.0]
                        .map(
                          (radius) => DropdownMenuItem<double>(
                            value: radius,
                            child: Text('${radius.toStringAsFixed(0)} km'),
                          ),
                        )
                        .toList(),
                    onChanged: (value) {
                      if (value == null || value == radiusKm) return;
                      setState(() => radiusKm = value);
                      if (nearbyLatitude != null && nearbyLongitude != null) {
                        _loadNearbyMesses(refreshLocation: false);
                      }
                    },
                  ),
                ),
              ],
            ),
            const SizedBox(height: 5),
            const Text(
              'Your location is used for this search only and is not saved.',
              style: TextStyle(color: smMuted, fontSize: 12),
            ),
          ],
          const SizedBox(height: 12),
          if (loadingMesses)
            const Padding(
              padding: EdgeInsets.all(24),
              child: Center(child: CircularProgressIndicator()),
            )
          else if (listErrorMessage != null)
            InfoCard(
              child: Column(
                children: [
                  const Icon(Icons.error_outline, color: Colors.red, size: 30),
                  const SizedBox(height: 8),
                  const Text('Could not load available messes'),
                  const SizedBox(height: 6),
                  Text(
                    listErrorMessage!,
                    textAlign: TextAlign.center,
                    style: const TextStyle(color: smMuted),
                  ),
                  TextButton(
                    onPressed: _refreshMesses,
                    child: const Text('Try again'),
                  ),
                ],
              ),
            )
          else if (filteredMesses.isEmpty)
            InfoCard(
              child: Column(
                children: [
                  const Icon(Icons.search_off, size: 34, color: smMuted),
                  const SizedBox(height: 8),
                  Text(
                    nearbyMode
                        ? availableMesses.isEmpty
                            ? (listEmptyMessage ?? 'No nearby messes found.')
                            : 'No nearby messes match your search.'
                        : availableMesses.isEmpty
                            ? 'No messes with available spaces right now.'
                            : 'No messes match your search.',
                    textAlign: TextAlign.center,
                    style: const TextStyle(color: smMuted),
                  ),
                ],
              ),
            )
          else ...[
            Text(
              nearbyMode
                  ? '${filteredMesses.length} nearby mess${filteredMesses.length == 1 ? '' : 'es'} within ${radiusKm.toStringAsFixed(0)} km'
                  : '${filteredMesses.length} mess${filteredMesses.length == 1 ? '' : 'es'} found',
              style: const TextStyle(color: smMuted, fontSize: 12),
            ),
            const SizedBox(height: 8),
            ...filteredMesses.map(_messCard),
          ],
          const Divider(height: 28),
          const Text(
            'Have a Mess ID?',
            style: TextStyle(fontSize: 17, fontWeight: FontWeight.bold),
          ),
          const SizedBox(height: 8),
          TextField(
            controller: id,
            textCapitalization: TextCapitalization.characters,
            decoration: const InputDecoration(
              labelText: 'Mess ID',
              hintText: 'Example: N-7555',
              border: OutlineInputBorder(),
            ),
          ),
          const SizedBox(height: 10),
          OutlinedButton(
            onPressed: checking ? null : _checkMess,
            child: Text(checking ? 'Checking...' : 'Search by Mess ID'),
          ),
          if (errorMessage != null) ...[
            const SizedBox(height: 10),
            Text(errorMessage!, style: const TextStyle(color: Colors.red, fontSize: 13)),
          ],
          if (mess != null) ...[
            const SizedBox(height: 14),
            InfoCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Expanded(
                        child: Text(
                          messName,
                          style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 18),
                        ),
                      ),
                      const StatusPill('Selected', color: Color(0xFFDDF2E8)),
                    ],
                  ),
                  const SizedBox(height: 10),
                  MenuLine('Mess ID', messCode),
                  MenuLine('Active members', '$activeMembers / $capacity'),
                  MenuLine('Address', address),
                ],
              ),
            ),
            const SizedBox(height: 12),
            if (!sent)
              SizedBox(
                width: double.infinity,
                child: FilledButton(
                  onPressed: sending ? null : _sendJoinRequest,
                  child: Text(sending ? 'Sending request...' : 'Send join request'),
                ),
              ),
            if (sent)
              const InfoCard(
                color: Color(0xFFDDF2E8),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('Request sent successfully!', style: TextStyle(fontWeight: FontWeight.bold, color: smGreen)),
                    SizedBox(height: 6),
                    Text('Your request is waiting for manager approval.'),
                  ],
                ),
              ),
          ],
          const SizedBox(height: 18),
          const InfoCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text('What happens next', style: TextStyle(fontWeight: FontWeight.bold)),
                StepLine('1', 'Request sent to the manager'),
                StepLine('2', 'Manager approves or rejects'),
                StepLine('3', 'Mess becomes your active mess'),
              ],
            ),
          ),
          const SizedBox(height: 12),
          const Text(
            'Already in a mess? Leave it from Profile → My mess before joining another. Your history is kept.',
            style: TextStyle(color: smMuted),
          ),
        ],
      ),
    );
  }
}

class ProfilePage extends StatefulWidget {
  const ProfilePage({super.key});

  @override
  State<ProfilePage> createState() => _ProfilePageState();
}

class _ProfilePageState extends State<ProfilePage> {
  Map<String, dynamic> user = {};
  Map<String, dynamic> membership = {};

  bool loading = true;
  String? errorMessage;
  bool leaving = false;

  @override
  void initState() {
    super.initState();
    _loadProfile();
  }

  String _value(dynamic value, [String fallback = 'Not provided']) {
    final result = value?.toString().trim() ?? '';
    return result.isEmpty ? fallback : result;
  }

  Future<void> _loadProfile({bool showLoading = true}) async {
    if (showLoading) {
      setState(() {
        loading = true;
      });
    }

    try {
      final response = await smartMessApi.get('/me');

      final rawUser = response['user'];
      final rawMembership = response['membership'];

      if (!mounted) return;

      setState(() {
        user = rawUser is Map ? Map<String, dynamic>.from(rawUser) : {};

        membership = rawMembership is Map
            ? Map<String, dynamic>.from(rawMembership)
            : {};

        loading = false;
        errorMessage = null;
      });
    } catch (error) {
      if (!mounted) return;

      setState(() {
        loading = false;
        errorMessage = error.toString();
      });
    }
  }

  String _initials(String name) {
    final parts = name
        .trim()
        .split(RegExp(r'\s+'))
        .where((part) => part.isNotEmpty)
        .toList();

    if (parts.isEmpty) return 'S';

    if (parts.length == 1) {
      return parts.first.substring(0, 1).toUpperCase();
    }

    return '${parts.first[0]}${parts.last[0]}'.toUpperCase();
  }

  Future<void> _editProfile() async {
    final updated = await Navigator.of(context).push<bool>(
      MaterialPageRoute(
        builder: (_) => _SimplePage(
          title: 'Edit profile',
          child: const EditProfilePage(),
        ),
      ),
    );

    if (!mounted) return;

    if (updated == true) {
      await _loadProfile();
      if (!mounted) return;

      _snack(context, 'Profile updated successfully.');
    }
  }

  Future<void> _changePassword() async {
    final changed = await Navigator.of(context).push<bool>(
      MaterialPageRoute(
        builder: (_) => const ChangePasswordPage(),
      ),
    );

    if (!mounted) return;

    if (changed == true) {
      _snack(context, 'Password changed successfully.');
    }
  }

  void _openNotifications() {
    Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => Scaffold(
          appBar: AppBar(
            title: const Text('Notifications'),
          ),
          body: const NotificationsPage(),
        ),
      ),
    );
  }

  Future<void> _confirmLeave() async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => AlertDialog(
        title: const Text('Leave this mess?'),
        content: const Text(
          'Are you sure you want to leave this mess? '
          'Your account and history will be preserved. '
          'You can join another mess later.',
        ),
        actions: [
          TextButton(
            onPressed: () {
              Navigator.of(dialogContext).pop(false);
            },
            child: const Text('Cancel'),
          ),
          FilledButton(
            onPressed: () {
              Navigator.of(dialogContext).pop(true);
            },
            child: const Text('Leave'),
          ),
        ],
      ),
    );

    if (confirmed != true || !mounted) return;

    setState(() {
      leaving = true;
    });

    try {
      // Send the actual leave request to the PHP backend.
      await smartMessApi.post('/messes/leave', {});

      if (!mounted) return;

      // Refresh the profile to show that the student has no active mess.
      await _loadProfile(showLoading: false);

      if (!mounted) return;

      _snack(
        context,
        'You have successfully left your mess. Your history is preserved.',
      );
    } catch (error) {
      if (!mounted) return;

      _snack(
        context,
        'Could not leave the mess: $error',
      );
    } finally {
      if (mounted) {
        setState(() {
          leaving = false;
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    if (loading) {
      return const Center(
        child: CircularProgressIndicator(),
      );
    }

    if (errorMessage != null) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(20),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Icon(
                Icons.error_outline,
                color: Colors.red,
                size: 35,
              ),
              const SizedBox(height: 10),
              const Text('Could not load your profile'),
              const SizedBox(height: 8),
              Text(
                errorMessage!,
                textAlign: TextAlign.center,
                style: const TextStyle(color: smMuted),
              ),
              TextButton(
                onPressed: () => _loadProfile(),
                child: const Text('Try again'),
              ),
            ],
          ),
        ),
      );
    }

    final fullName = _value(user['full_name'], 'Student');
    final loginId = _value(user['login_id']);
    final phone = _value(user['phone']);
    final email = _value(user['email']);

    final room = _value(membership['room_label'], 'Not assigned');
    final messName = _value(
      membership['mess_name'],
      'No active mess',
    );

    return RefreshIndicator(
      onRefresh: () => _loadProfile(showLoading: false),
      child: ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.all(18),
        children: [
          InfoCard(
            child: Row(
              children: [
                CircleAvatar(
                  radius: 32,
                  backgroundColor: const Color(0xFF0D352B),
                  child: Text(
                    _initials(fullName),
                    style: const TextStyle(
                      color: Colors.white,
                      fontWeight: FontWeight.bold,
                      fontSize: 21,
                    ),
                  ),
                ),
                const SizedBox(width: 14),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        fullName,
                        style: const TextStyle(
                          fontSize: 19,
                          fontWeight: FontWeight.bold,
                        ),
                      ),
                      const SizedBox(height: 4),
                      Text(
                        loginId,
                        style: const TextStyle(color: smMuted),
                      ),
                      const SizedBox(height: 5),
                      const StatusPill(
                        'Student account',
                        color: Color(0xFFDDF2E8),
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: 18),
          const Text(
            'Personal information',
            style: TextStyle(
              fontWeight: FontWeight.bold,
              fontSize: 17,
            ),
          ),
          const SizedBox(height: 10),
          InfoCard(
            child: Column(
              children: [
                MenuLine('Full name', fullName),
                MenuLine('Student ID', loginId),
                MenuLine('Phone', phone),
                MenuLine('Email', email),
              ],
            ),
          ),
          const SizedBox(height: 18),
          const Text(
            'Mess information',
            style: TextStyle(
              fontWeight: FontWeight.bold,
              fontSize: 17,
            ),
          ),
          const SizedBox(height: 10),
          InfoCard(
            child: Column(
              children: [
                MenuLine('My mess', messName),
                MenuLine('Room', room),
                MenuLine('Block', _value(membership['block_name'], 'Not assigned')),
                MenuLine('Floor', _value(membership['floor_name'], 'Not assigned')),
              ],
            ),
          ),
          const SizedBox(height: 18),
          SizedBox(
            width: double.infinity,
            child: FilledButton.icon(
              onPressed: _editProfile,
              icon: const Icon(Icons.edit_outlined),
              label: const Text('Edit profile'),
            ),
          ),
          const SizedBox(height: 10),
          OutlinedButton.icon(
            onPressed: _changePassword,
            icon: const Icon(Icons.lock_outline),
            label: const Text('Change password'),
          ),
          OutlinedButton.icon(
            onPressed: _openNotifications,
            icon: const Icon(Icons.notifications_outlined),
            label: const Text('Notifications'),
          ),
          OutlinedButton.icon(
            onPressed: () => _open(context, 'Report a problem'),
            icon: const Icon(Icons.report_problem_outlined),
            label: const Text('Report a problem'),
          ),
          if (membership.isNotEmpty)
            OutlinedButton.icon(
              onPressed: leaving ? null : _confirmLeave,
              icon: leaving
                  ? const SizedBox(
                      width: 18,
                      height: 18,
                      child: CircularProgressIndicator(
                        strokeWidth: 2,
                      ),
                    )
                  : const Icon(Icons.logout),
              label: Text(
                leaving ? 'Leaving...' : 'Leave this mess',
              ),
            )
          else
            OutlinedButton.icon(
              onPressed: () => _open(context, 'Join a mess'),
              icon: const Icon(Icons.group_add_outlined),
              label: const Text('Join a mess'),
            ),
          const SizedBox(height: 8),
          const Text(
            'Leaving keeps your history. You can join another mess with a new Mess ID.',
            textAlign: TextAlign.center,
            style: TextStyle(color: smMuted),
          ),
        ],
      ),
    );
  }
}

class EditProfilePage extends StatefulWidget {
  const EditProfilePage({super.key});

  @override
  State<EditProfilePage> createState() => _EditProfilePageState();
}

class _EditProfilePageState extends State<EditProfilePage> {
  final name = TextEditingController();
  String loginId = '';
  String email = '';
  String phone = '';
  bool emailVerified = false;
  bool phoneVerified = false;
  bool loading = true;
  bool saving = false;
  String? errorMessage;

  @override
  void initState() {
    super.initState();
    _loadProfile();
  }

  @override
  void dispose() {
    name.dispose();
    super.dispose();
  }

  Future<void> _loadProfile() async {
    setState(() {
      loading = true;
      errorMessage = null;
    });
    try {
      final response = await smartMessApi.get('/me');
      final rawUser = response['user'];
      if (rawUser is! Map) throw Exception('Invalid profile response from server.');
      final user = Map<String, dynamic>.from(rawUser);
      if (!mounted) return;
      setState(() {
        name.text = user['full_name']?.toString() ?? '';
        loginId = user['login_id']?.toString() ?? '';
        email = user['email']?.toString() ?? '';
        phone = user['phone']?.toString() ?? '';
        emailVerified = user['email_verified_at'] != null;
        // Phone numbers are profile-only and are not verified or used for login.
        phoneVerified = false;
        loading = false;
      });
    } catch (error) {
      if (!mounted) return;
      setState(() {
        loading = false;
        errorMessage = error.toString();
      });
    }
  }

  Future<void> _saveProfile() async {
    final fullName = name.text.trim();
    if (fullName.isEmpty) {
      _snack(context, 'Full name cannot be empty.');
      return;
    }
    setState(() => saving = true);
    try {
      await smartMessApi.put('/me', {'full_name': fullName});
      if (!mounted) return;
      Navigator.of(context).pop(true);
    } catch (error) {
      if (!mounted) return;
      _snack(context, 'Could not update profile: $error');
    } finally {
      if (mounted) setState(() => saving = false);
    }
  }

  Future<void> _changeContact(String type, String currentValue) async {
    final updated = await Navigator.of(context).push<bool>(
      MaterialPageRoute(
        builder: (_) => ChangeContactPage(contactType: type, currentValue: currentValue),
      ),
    );
    if (!mounted) return;
    if (updated == true) await _loadProfile();
  }

  @override
  Widget build(BuildContext context) {
    if (loading) return const Center(child: CircularProgressIndicator());
    if (errorMessage != null) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(20),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Icon(Icons.error_outline, color: Colors.red, size: 35),
              const SizedBox(height: 10),
              const Text('Could not load profile details'),
              const SizedBox(height: 8),
              Text(errorMessage!, textAlign: TextAlign.center),
              TextButton(onPressed: _loadProfile, child: const Text('Try again')),
            ],
          ),
        ),
      );
    }

    final emailLabel = email.isEmpty ? 'Email' : (emailVerified ? 'Email · Verified' : 'Email · Not verified');
    final phoneLabel = phone.isEmpty ? 'Phone number' : (phoneVerified ? 'Phone number · Verified' : 'Phone number · Not verified');

    return ListView(
      padding: const EdgeInsets.all(18),
      children: [
        const Text('Update your personal information here.', style: TextStyle(color: smMuted)),
        const SizedBox(height: 20),
        TextField(
          controller: name,
          decoration: const InputDecoration(
            labelText: 'Full name',
            prefixIcon: Icon(Icons.person_outline),
            border: OutlineInputBorder(),
          ),
          textCapitalization: TextCapitalization.words,
        ),
        const SizedBox(height: 20),
        const Text('Account information', style: TextStyle(fontSize: 17, fontWeight: FontWeight.bold)),
        const SizedBox(height: 12),
        TextFormField(
          initialValue: loginId,
          readOnly: true,
          decoration: const InputDecoration(
            labelText: 'Student ID / Login ID',
            prefixIcon: Icon(Icons.badge_outlined),
            border: OutlineInputBorder(),
          ),
        ),
        const SizedBox(height: 14),
        TextFormField(
          initialValue: email.isEmpty ? 'Not provided' : email,
          readOnly: true,
          decoration: InputDecoration(
            labelText: emailLabel,
            prefixIcon: const Icon(Icons.email_outlined),
            border: const OutlineInputBorder(),
          ),
        ),
        const SizedBox(height: 8),
        OutlinedButton.icon(
          onPressed: () => _changeContact('email', email),
          icon: const Icon(Icons.mark_email_read_outlined),
          label: Text(email.isEmpty ? 'Add email address' : 'Change email address'),
        ),
        const SizedBox(height: 14),
        TextFormField(
          initialValue: phone.isEmpty ? 'Not provided' : phone,
          readOnly: true,
          decoration: InputDecoration(
            labelText: phoneLabel,
            prefixIcon: const Icon(Icons.phone_outlined),
            border: const OutlineInputBorder(),
          ),
        ),
        const SizedBox(height: 8),
        OutlinedButton.icon(
          onPressed: () => _changeContact('phone', phone),
          icon: const Icon(Icons.phone_android_outlined),
          label: Text(phone.isEmpty ? 'Add phone number' : 'Change phone number'),
        ),
        const SizedBox(height: 24),
        SizedBox(
          width: double.infinity,
          child: FilledButton.icon(
            onPressed: saving ? null : _saveProfile,
            icon: saving
                ? const SizedBox(
                    width: 18,
                    height: 18,
                    child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white),
                  )
                : const Icon(Icons.save_outlined),
            label: Text(saving ? 'Saving...' : 'Save profile'),
          ),
        ),
      ],
    );
  }
}

class ChangeContactPage extends StatefulWidget {
  final String contactType;
  final String currentValue;

  const ChangeContactPage({
    super.key,
    required this.contactType,
    required this.currentValue,
  });

  @override
  State<ChangeContactPage> createState() => _ChangeContactPageState();
}

class _ChangeContactPageState extends State<ChangeContactPage> {
  late final TextEditingController _value;
  final TextEditingController _otp = TextEditingController();
  String? _challengeId;
  String _maskedDestination = '';
  bool _loading = false;

  @override
  void initState() {
    super.initState();
    _value = TextEditingController(text: widget.currentValue);
  }

  @override
  void dispose() {
    _value.dispose();
    _otp.dispose();
    super.dispose();
  }

  Future<void> _requestCode() async {
    final value = _value.text.trim();
    if (value.isEmpty) {
      _show('Enter your new ${widget.contactType}.');
      return;
    }
    setState(() => _loading = true);
    try {
      final result = await smartMessApi.requestContactChange(
        contactType: widget.contactType,
        value: value,
      );
      if (!mounted) return;
      setState(() {
        _challengeId = result['challenge_id']?.toString();
        _maskedDestination = result['masked_destination']?.toString() ?? '';
      });
    } catch (error) {
      _show('Could not send verification code: $error');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _savePhone() async {
    setState(() => _loading = true);
    try {
      await smartMessApi.updatePhoneNumber(_value.text.trim());
      if (!mounted) return;
      Navigator.of(context).pop(true);
    } catch (error) {
      _show('Could not save phone number: $error');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _verifyCode() async {
    if (_challengeId == null || _otp.text.trim().length != 6) {
      _show('Enter the six-digit verification code.');
      return;
    }
    setState(() => _loading = true);
    try {
      await smartMessApi.verifyContactChange(
        contactType: widget.contactType,
        challengeId: _challengeId!,
        otp: _otp.text.trim(),
      );
      if (!mounted) return;
      Navigator.of(context).pop(true);
    } catch (error) {
      _show('Could not verify contact: $error');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  void _show(String message) {
    if (mounted) _snack(context, message);
  }

  @override
  Widget build(BuildContext context) {
    final isEmail = widget.contactType == 'email';
    final label = isEmail ? 'Email address' : 'Phone number';
    return Scaffold(
      appBar: AppBar(title: Text(isEmail ? 'Change email' : 'Change phone')),
      body: ListView(
        padding: const EdgeInsets.all(20),
        children: [
          Text(
            _challengeId == null
                ? (isEmail
                    ? 'Enter the new $label. We will send a verification code to it.'
                    : 'Enter a phone number. It is optional and will be saved without verification.')
                : 'Enter the six-digit code sent to $_maskedDestination.',
            style: const TextStyle(color: smMuted),
          ),
          const SizedBox(height: 18),
          if (_challengeId == null) ...[
            TextField(
              controller: _value,
              keyboardType: isEmail ? TextInputType.emailAddress : TextInputType.phone,
              decoration: InputDecoration(
                labelText: 'New $label',
                prefixIcon: Icon(isEmail ? Icons.email_outlined : Icons.phone_outlined),
              ),
            ),
            const SizedBox(height: 18),
            FilledButton(
              onPressed: _loading ? null : (isEmail ? _requestCode : _savePhone),
              child: Text(
                _loading
                    ? (isEmail ? 'Sending code...' : 'Saving...')
                    : (isEmail ? 'Send verification code' : 'Save phone number'),
              ),
            ),
          ] else ...[
            TextField(
              controller: _otp,
              keyboardType: TextInputType.number,
              maxLength: 6,
              decoration: const InputDecoration(labelText: 'Six-digit verification code'),
            ),
            const SizedBox(height: 18),
            FilledButton(
              onPressed: _loading ? null : _verifyCode,
              child: Text(_loading ? 'Verifying...' : 'Verify and save'),
            ),
          ],
        ],
      ),
    );
  }
}

class ChangePasswordPage extends StatefulWidget {
  const ChangePasswordPage({super.key});

  @override
  State<ChangePasswordPage> createState() => _ChangePasswordPageState();
}

class _ChangePasswordPageState extends State<ChangePasswordPage> {
  final currentPassword = TextEditingController();
  final newPassword = TextEditingController();
  final confirmPassword = TextEditingController();

  bool saving = false;

  bool hideCurrent = true;
  bool hideNew = true;
  bool hideConfirm = true;

  @override
  void dispose() {
    currentPassword.dispose();
    newPassword.dispose();
    confirmPassword.dispose();
    super.dispose();
  }

  Future<void> _changePassword() async {
    final current = currentPassword.text;
    final newValue = newPassword.text;
    final confirmation = confirmPassword.text;

    if (current.isEmpty || newValue.isEmpty || confirmation.isEmpty) {
      _snack(context, 'Please fill in all password fields.');
      return;
    }

    if (newValue.length < 8) {
      _snack(context, 'New password must have at least 8 characters.');
      return;
    }

    if (newValue != confirmation) {
      _snack(context, 'New passwords do not match.');
      return;
    }

    if (current == newValue) {
      _snack(context, 'Choose a different new password.');
      return;
    }

    setState(() {
      saving = true;
    });

    try {
      await smartMessApi.post('/me/change-password', {
        'current_password': current,
        'new_password': newValue,
      });

      if (!mounted) return;

      Navigator.of(context).pop(true);
    } catch (error) {
      if (!mounted) return;

      _snack(
        context,
        'Could not change password: $error',
      );
    } finally {
      if (mounted) {
        setState(() {
          saving = false;
        });
      }
    }
  }

  Widget _passwordField({
    required String label,
    required TextEditingController controller,
    required bool hidden,
    required VoidCallback toggleVisibility,
  }) {
    return TextField(
      controller: controller,
      obscureText: hidden,
      decoration: InputDecoration(
        labelText: label,
        border: const OutlineInputBorder(),
        prefixIcon: const Icon(Icons.lock_outline),
        suffixIcon: IconButton(
          onPressed: toggleVisibility,
          icon: Icon(
            hidden ? Icons.visibility_off : Icons.visibility,
          ),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Change password'),
      ),
      body: ListView(
        padding: const EdgeInsets.all(20),
        children: [
          const Icon(
            Icons.security,
            size: 55,
            color: smGreen,
          ),
          const SizedBox(height: 12),
          const Text(
            'Update your account password',
            textAlign: TextAlign.center,
            style: TextStyle(
              fontSize: 19,
              fontWeight: FontWeight.bold,
            ),
          ),
          const SizedBox(height: 8),
          const Text(
            'Enter your current password and choose a new password with at least 8 characters.',
            textAlign: TextAlign.center,
            style: TextStyle(color: smMuted),
          ),
          const SizedBox(height: 28),
          _passwordField(
            label: 'Current password',
            controller: currentPassword,
            hidden: hideCurrent,
            toggleVisibility: () {
              setState(() {
                hideCurrent = !hideCurrent;
              });
            },
          ),
          const SizedBox(height: 16),
          _passwordField(
            label: 'New password',
            controller: newPassword,
            hidden: hideNew,
            toggleVisibility: () {
              setState(() {
                hideNew = !hideNew;
              });
            },
          ),
          const SizedBox(height: 16),
          _passwordField(
            label: 'Confirm new password',
            controller: confirmPassword,
            hidden: hideConfirm,
            toggleVisibility: () {
              setState(() {
                hideConfirm = !hideConfirm;
              });
            },
          ),
          const SizedBox(height: 24),
          SizedBox(
            width: double.infinity,
            child: FilledButton.icon(
              onPressed: saving ? null : _changePassword,
              icon: saving
                  ? const SizedBox(
                      height: 18,
                      width: 18,
                      child: CircularProgressIndicator(
                        strokeWidth: 2,
                      ),
                    )
                  : const Icon(Icons.save_outlined),
              label: Text(
                saving ? 'Updating...' : 'Update password',
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class MealPlanPage extends StatefulWidget {
  const MealPlanPage({super.key});

  @override
  State<MealPlanPage> createState() => _MealPlanPageState();
}

class _MealPlanPageState extends State<MealPlanPage> {
  late DateTime date;

  List<Map<String, dynamic>> plans = [];
  List<Map<String, dynamic>> menus = [];
  List<Map<String, dynamic>> weeklyMenuTemplates = [];
  Map<String, dynamic> wallet = {};
  List<Map<String, dynamic>> walletTopupRequests = [];
  Map<String, double> mealPrices = {
    'breakfast': 30,
    'lunch': 50,
    'dinner': 40,
  };

  bool breakfast = false;
  bool lunch = false;
  bool dinner = false;

  bool loading = true;
  bool saving = false;

  String? errorMessage;
  String? menuLoadError;

  @override
  void initState() {
    super.initState();
    date = _earliestMealDate();
    _loadPlans();
  }

  DateTime _earliestMealDate() {
    final now = DateTime.now();

    final today = DateTime(
      now.year,
      now.month,
      now.day,
    );

    final deadline = DateTime(
      now.year,
      now.month,
      now.day,
      21,
    );

    // Before 9 PM: tomorrow is available.
    // At or after 9 PM: the day after tomorrow is available.
    return now.isBefore(deadline)
        ? today.add(const Duration(days: 1))
        : today.add(const Duration(days: 2));
  }

  String _dateKey(DateTime value) {
    final year = value.year;
    final month = value.month.toString().padLeft(2, '0');
    final day = value.day.toString().padLeft(2, '0');

    return '$year-$month-$day';
  }

  String _displayDate(DateTime value) {
    return '${_weekday(value.weekday)}, '
        '${value.day} ${_month(value.month)} ${value.year}';
  }

  bool _toBool(dynamic value) {
    if (value is bool) return value;

    return value?.toString() == '1' ||
        value?.toString().toLowerCase() == 'true';
  }

  double _number(dynamic value) {
    return double.tryParse(value?.toString() ?? '') ?? 0;
  }

  String _money(dynamic value) => '৳${_number(value).toStringAsFixed(2)}';

  double _mealPrice(String mealType) {
    final plan = selectedPlan;
    final status = plan?['${mealType}_reservation_status'];
    final savedPrice = plan?['${mealType}_reserved_price'];
    if ((status == 'reserved' || status == 'charged') && savedPrice != null) {
      return _number(savedPrice);
    }
    return mealPrices[mealType] ?? 0;
  }

  double get _selectedMealCost =>
      (breakfast ? _mealPrice('breakfast') : 0) +
      (lunch ? _mealPrice('lunch') : 0) +
      (dinner ? _mealPrice('dinner') : 0);

  Map<String, dynamic>? get selectedMenu {
    final selectedDate = _dateKey(date);

    // Prefer a menu published specifically for this date.
    for (final menu in menus) {
      if (menu['menu_date'].toString().startsWith(selectedDate)) {
        return menu;
      }
    }

    // Weekly templates use Sunday=0 through Saturday=6.
    final weekday = date.weekday % 7;
    for (final template in weeklyMenuTemplates) {
      if (int.tryParse(template['weekday'].toString()) == weekday) {
        return {
          ...template,
          'menu_date': selectedDate,
          'is_weekly_template': true,
        };
      }
    }

    return null;
  }

  String _menuItemText(String mealType) {
    final item = selectedMenu?[mealType]?.toString().trim() ?? '';

    if (item.isNotEmpty) return item;
    if (menuLoadError != null) return 'Could not load this date’s menu';
    return 'Not published for this date';
  }

  Map<String, dynamic>? get selectedPlan {
    final selectedDate = _dateKey(date);

    for (final plan in plans) {
      if (plan['plan_date'].toString().startsWith(selectedDate)) {
        return plan;
      }
    }

    return null;
  }

  void _applySelectedPlan() {
    final plan = selectedPlan;

    breakfast = _toBool(plan?['breakfast']);
    lunch = _toBool(plan?['lunch']);
    dinner = _toBool(plan?['dinner']);
  }

  bool get _hasUnreservedSelections {
    final plan = selectedPlan;
    if (plan == null) return false;
    return (breakfast && plan['breakfast_reservation_status'] != 'reserved') ||
        (lunch && plan['lunch_reservation_status'] != 'reserved') ||
        (dinner && plan['dinner_reservation_status'] != 'reserved');
  }

  Future<void> _loadPlans({bool showLoading = true}) async {
    if (showLoading) {
      setState(() {
        loading = true;
        errorMessage = null;
      });
    }

    try {
      final menuFuture = smartMessApi.get('/menus').catchError(
        (Object error) => <String, dynamic>{
          '_load_error': error.toString(),
        },
      );

      final results = await Future.wait([
        smartMessApi.get('/meal-plans'),
        smartMessApi.get('/meal-wallet'),
        smartMessApi.get('/meal-prices'),
        menuFuture,
      ]);

      final result = results[0];
      final walletResult = results[1];
      final priceResult = results[2];
      final menuResult = results[3];

      final records = result['plans'] as List? ?? [];
      final loadedPlans = records
          .map((item) => Map<String, dynamic>.from(item as Map))
          .toList();
      final loadedWallet = Map<String, dynamic>.from(walletResult['wallet'] as Map);
      final loadedTopupRequests =
          (walletResult['topup_requests'] as List? ?? [])
              .map((item) => Map<String, dynamic>.from(item as Map))
              .toList();
      final loadedMenus = (menuResult['menus'] as List? ?? [])
          .map((item) => Map<String, dynamic>.from(item as Map))
          .toList();
      final loadedWeeklyTemplates =
          (menuResult['weekly_templates'] as List? ?? [])
              .map((item) => Map<String, dynamic>.from(item as Map))
              .toList();
      final loadedMenuError = menuResult['_load_error']?.toString();

      final loadedPrices = <String, double>{
        'breakfast': 30,
        'lunch': 50,
        'dinner': 40,
      };
      for (final item in priceResult['prices'] as List? ?? []) {
        final price = Map<String, dynamic>.from(item as Map);
        final mealType = price['meal_type']?.toString() ?? '';
        if (loadedPrices.containsKey(mealType)) {
          loadedPrices[mealType] = _number(price['price']);
        }
      }

      if (!mounted) return;

      setState(() {
        plans = loadedPlans;
        menus = loadedMenus;
        weeklyMenuTemplates = loadedWeeklyTemplates;
        menuLoadError = loadedMenuError;
        wallet = loadedWallet;
        walletTopupRequests = loadedTopupRequests;
        mealPrices = loadedPrices;

        plans.sort(
          (a, b) =>
              b['plan_date'].toString().compareTo(a['plan_date'].toString()),
        );

        _applySelectedPlan();

        loading = false;
        errorMessage = null;
      });
    } catch (error) {
      if (!mounted) return;

      setState(() {
        loading = false;
        errorMessage = error.toString();
      });
    }
  }

  void _changeDate(int days) {
    final newDate = date.add(Duration(days: days));

    if (newDate.isBefore(_earliestMealDate())) {
      _message(
        'This date is locked. Meal plans must be submitted '
        'by 9:00 PM on the previous day.',
      );
      return;
    }

    setState(() {
      date = newDate;
      _applySelectedPlan();
    });
  }

  Future<void> _pickDate() async {
    final earliestDate = _earliestMealDate();

    final picked = await showDatePicker(
      context: context,
      initialDate:
          date.isBefore(earliestDate) ? earliestDate : date,
      firstDate: earliestDate,
      lastDate: DateTime(2100),
    );

    if (picked != null && mounted) {
      setState(() {
        date = picked;
        _applySelectedPlan();
      });
    }
  }

  void _message(String text) {
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text(text)),
    );
  }

  Future<void> _savePlan() async {
    if (saving) return;

    if (date.isBefore(_earliestMealDate())) {
      _message(
        'The deadline has passed. Contact your manager '
        'for changes.',
      );
      return;
    }

    setState(() {
      saving = true;
    });

    try {
      await smartMessApi.post(
        '/meal-plans',
        {
          'plan_date': _dateKey(date),
          'breakfast': breakfast ? 1 : 0,
          'lunch': lunch ? 1 : 0,
          'dinner': dinner ? 1 : 0,
        },
      );

      await _loadPlans(showLoading: false);

      if (!mounted) return;

      _message('Meal plan saved. The required amount has been reserved from your wallet.');
    } catch (error) {
      if (!mounted) return;

      _message('Could not save meal plan: $error');
    } finally {
      if (mounted) {
        setState(() {
          saving = false;
        });
      }
    }
  }


  List<Map<String, dynamic>> get _monthlyMealHistory {
    final now = DateTime.now();
    final monthPrefix =
        '${now.year}-${now.month.toString().padLeft(2, '0')}';
    final today = DateTime(now.year, now.month, now.day);

    final history = plans.where((plan) {
      final rawDate = plan['plan_date']?.toString() ?? '';
      if (!rawDate.startsWith(monthPrefix)) return false;

      final parsedDate = DateTime.tryParse(rawDate);
      if (parsedDate == null) return false;

      final mealDay =
          DateTime(parsedDate.year, parsedDate.month, parsedDate.day);
      if (mealDay.isAfter(today)) return false;

      return const ['breakfast', 'lunch', 'dinner'].any(
        (mealType) =>
            plan['${mealType}_reservation_status']?.toString() == 'charged',
      );
    }).toList();

    history.sort(
      (a, b) =>
          b['plan_date'].toString().compareTo(a['plan_date'].toString()),
    );
    return history;
  }

  String _mealLabel(String mealType) {
    switch (mealType) {
      case 'breakfast':
        return 'Breakfast';
      case 'lunch':
        return 'Lunch';
      case 'dinner':
        return 'Dinner';
      default:
        return 'Meal';
    }
  }

  Future<void> _rateMeal(
    DateTime mealDate,
    String mealType,
    Map<String, dynamic> plan,
  ) async {
    final existingRating = int.tryParse(
      plan['${mealType}_rating']?.toString() ?? '',
    );

    final submitted = await _showMealRatingDialog(
      context,
      mealDate: mealDate,
      mealType: mealType,
      existingRating: existingRating,
      existingComment:
          plan['${mealType}_rating_comment']?.toString(),
    );

    if (submitted && mounted) {
      await _loadPlans(showLoading: false);
      if (!mounted) return;
      _message(
        existingRating == null
            ? 'Thanks for rating this meal.'
            : 'Your rating has been updated.',
      );
    }
  }

  Widget _historyMealRow(
    DateTime mealDate,
    String mealType,
    Map<String, dynamic> plan,
  ) {
    final rating = int.tryParse(
      plan['${mealType}_rating']?.toString() ?? '',
    );
    final hasRating = rating != null && rating >= 1 && rating <= 5;

    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 8),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Container(
                width: 38,
                height: 38,
                decoration: BoxDecoration(
                  color: const Color(0xFFEAF5EF),
                  borderRadius: BorderRadius.circular(11),
                ),
                child: const Icon(Icons.restaurant, color: smGreen, size: 20),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Text(
                      _mealLabel(mealType),
                      softWrap: true,
                      style: const TextStyle(fontWeight: FontWeight.w700),
                    ),
                    const SizedBox(height: 3),
                    Text(
                      hasRating
                          ? 'Your rating: $rating / 5'
                          : 'Served · Not rated yet',
                      softWrap: true,
                      style: const TextStyle(color: smMuted, fontSize: 12),
                    ),
                  ],
                ),
              ),
            ],
          ),
          const SizedBox(height: 6),
          Align(
            alignment: Alignment.centerRight,
            child: OutlinedButton.icon(
              onPressed: () => _rateMeal(mealDate, mealType, plan),
              icon: Icon(
                hasRating ? Icons.edit_outlined : Icons.star_border,
                size: 17,
              ),
              label: Text(hasRating ? 'Edit rating' : 'Rate meal'),
            ),
          ),
        ],
      ),
    );
  }

  Widget _mealHistorySection() {
    final now = DateTime.now();
    final history = _monthlyMealHistory;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        const SizedBox(height: 22),
        const Divider(height: 1),
        const SizedBox(height: 20),
        Text(
          'Meal history · ${_month(now.month)} ${now.year}',
          style: const TextStyle(
            fontSize: 18,
            fontWeight: FontWeight.bold,
          ),
        ),
        const SizedBox(height: 6),
        const Text(
          'Your served meals are grouped by date. You can rate each meal or update your feedback later.',
          style: TextStyle(color: smMuted),
        ),
        const SizedBox(height: 12),
        if (history.isEmpty)
          const InfoCard(
            child: Text(
              'No served meals have been recorded for this month yet.',
              style: TextStyle(color: smMuted),
            ),
          )
        else
          ...history.map((plan) {
            final rawDate = plan['plan_date']?.toString() ?? '';
            final parsedDate = DateTime.tryParse(rawDate);
            final mealDate = parsedDate == null
                ? DateTime.now()
                : DateTime(
                    parsedDate.year,
                    parsedDate.month,
                    parsedDate.day,
                  );
            final servedMeals = const ['breakfast', 'lunch', 'dinner']
                .where(
                  (mealType) =>
                      plan['${mealType}_reservation_status']?.toString() ==
                      'charged',
                )
                .toList();

            return Card(
              margin: const EdgeInsets.only(bottom: 10),
              child: Padding(
                padding: const EdgeInsets.symmetric(
                  horizontal: 14,
                  vertical: 10,
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        const Icon(
                          Icons.calendar_today_outlined,
                          size: 17,
                          color: smGreen,
                        ),
                        const SizedBox(width: 8),
                        Text(
                          _displayDate(mealDate),
                          style: const TextStyle(fontWeight: FontWeight.bold),
                        ),
                      ],
                    ),
                    const Divider(height: 18),
                    for (var index = 0; index < servedMeals.length; index++) ...[
                      _historyMealRow(
                        mealDate,
                        servedMeals[index],
                        plan,
                      ),
                      if (index < servedMeals.length - 1)
                        const Divider(height: 1),
                    ],
                  ],
                ),
              ),
            );
          }),
      ],
    );
  }

  Future<void> _requestWalletTopup() async {
    final amountController = TextEditingController();
    final transactionController = TextEditingController();
    final noteController = TextEditingController();
    final formKey = GlobalKey<FormState>();
    var paymentMethod = 'bkash';
    var submitting = false;
    var dialogError = '';

    await showDialog<void>(
      context: context,
      barrierDismissible: false,
      builder: (dialogContext) {
        return StatefulBuilder(
          builder: (dialogContext, setDialogState) {
            return AlertDialog(
              title: const Text('Request wallet top-up'),
              content: SingleChildScrollView(
                child: Form(
                  key: formKey,
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Text(
                        'Submit your payment details. Your balance will '
                        'increase only after the manager verifies the payment.',
                        style: TextStyle(color: smMuted),
                      ),
                      const SizedBox(height: 14),
                      TextFormField(
                        controller: amountController,
                        keyboardType: const TextInputType.numberWithOptions(
                          decimal: true,
                        ),
                        decoration: const InputDecoration(
                          labelText: 'Amount (৳)',
                          hintText: 'Example: 500',
                          border: OutlineInputBorder(),
                        ),
                        validator: (value) {
                          final amount = double.tryParse(value?.trim() ?? '');
                          if (amount == null ||
                              !amount.isFinite ||
                              amount < 0.01 ||
                              amount > 1000000) {
                            return 'Enter an amount between ৳0.01 and ৳1,000,000.';
                          }
                          return null;
                        },
                      ),
                      const SizedBox(height: 12),
                      DropdownButtonFormField<String>(
                        initialValue: paymentMethod,
                        decoration: const InputDecoration(
                          labelText: 'Payment method',
                          border: OutlineInputBorder(),
                        ),
                        items: const [
                          DropdownMenuItem(
                            value: 'bkash',
                            child: Text('bKash'),
                          ),
                          DropdownMenuItem(
                            value: 'nagad',
                            child: Text('Nagad'),
                          ),
                          DropdownMenuItem(
                            value: 'cash',
                            child: Text('Cash'),
                          ),
                          DropdownMenuItem(
                            value: 'other',
                            child: Text('Other'),
                          ),
                        ],
                        onChanged: submitting
                            ? null
                            : (value) {
                                if (value == null) return;
                                setDialogState(() {
                                  paymentMethod = value;
                                });
                              },
                      ),
                      const SizedBox(height: 12),
                      TextFormField(
                        controller: transactionController,
                        decoration: InputDecoration(
                          labelText: 'Transaction ID / reference',
                          hintText: paymentMethod == 'cash'
                              ? 'Optional for cash'
                              : 'Enter the payment reference',
                          border: const OutlineInputBorder(),
                        ),
                        validator: (value) {
                          final reference = value?.trim() ?? '';
                          if (paymentMethod == 'bkash' ||
                              paymentMethod == 'nagad') {
                            if (reference.isEmpty) {
                              return 'Transaction ID is required for this method.';
                            }
                          }
                          if (reference.length > 100) {
                            return 'Use 100 characters or fewer.';
                          }
                          return null;
                        },
                      ),
                      const SizedBox(height: 12),
                      TextFormField(
                        controller: noteController,
                        maxLength: 255,
                        decoration: const InputDecoration(
                          labelText: 'Note (optional)',
                          hintText: 'For example, sender name or last digits',
                          border: OutlineInputBorder(),
                        ),
                      ),
                      if (dialogError.isNotEmpty) ...[
                        const SizedBox(height: 8),
                        Text(
                          dialogError,
                          style: const TextStyle(color: Colors.red),
                        ),
                      ],
                    ],
                  ),
                ),
              ),
              actions: [
                TextButton(
                  onPressed: submitting
                      ? null
                      : () => Navigator.of(dialogContext).pop(),
                  child: const Text('Cancel'),
                ),
                FilledButton(
                  onPressed: submitting
                      ? null
                      : () async {
                          if (!(formKey.currentState?.validate() ?? false)) {
                            return;
                          }
                          setDialogState(() {
                            submitting = true;
                            dialogError = '';
                          });
                          try {
                            await smartMessApi.post(
                              '/meal-wallet/top-up-requests',
                              {
                                'amount': double.parse(
                                  amountController.text.trim(),
                                ),
                                'payment_method': paymentMethod,
                                'transaction_id':
                                    transactionController.text.trim(),
                                'student_note': noteController.text.trim(),
                              },
                            );
                            if (!mounted || !dialogContext.mounted) return;
                            Navigator.of(dialogContext).pop();
                            await _loadPlans(showLoading: false);
                            if (mounted) {
                              _message(
                                'Top-up request submitted. Your wallet will '
                                'be credited after manager approval.',
                              );
                            }
                          } catch (error) {
                            if (!dialogContext.mounted) return;
                            setDialogState(() {
                              submitting = false;
                              dialogError =
                                  'Could not submit request: $error';
                            });
                          }
                        },
                  child: submitting
                      ? const SizedBox(
                          width: 18,
                          height: 18,
                          child: CircularProgressIndicator(strokeWidth: 2),
                        )
                      : const Text('Submit request'),
                ),
              ],
            );
          },
        );
      },
    );

    amountController.dispose();
    transactionController.dispose();
    noteController.dispose();
  }

  @override
  Widget build(BuildContext context) {
    if (loading) {
      return const Center(
        child: CircularProgressIndicator(
          color: smGreen,
        ),
      );
    }

    if (errorMessage != null) {
      return ListView(
        padding: const EdgeInsets.all(18),
        children: [
          const SizedBox(height: 60),
          const Icon(
            Icons.error_outline,
            color: Colors.red,
            size: 48,
          ),
          const SizedBox(height: 12),
          const Text(
            'Could not load your meal plans.',
            textAlign: TextAlign.center,
            style: TextStyle(fontWeight: FontWeight.bold),
          ),
          const SizedBox(height: 8),
          Text(
            errorMessage!,
            textAlign: TextAlign.center,
            style: const TextStyle(color: smMuted),
          ),
          const SizedBox(height: 16),
          Center(
            child: FilledButton(
              onPressed: () => _loadPlans(),
              child: const Text('Try again'),
            ),
          ),
        ],
      );
    }

    return RefreshIndicator(
      onRefresh: () => _loadPlans(),
      child: ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.all(18),
        children: [
          GestureDetector(
            behavior: HitTestBehavior.opaque,
            onTap: _requestWalletTopup,
            child: InfoCard(
              color: const Color(0xFFEAF5EE),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    mainAxisAlignment: MainAxisAlignment.spaceBetween,
                    children: [
                      const Text(
                        'Meal wallet',
                        style: TextStyle(
                          fontWeight: FontWeight.bold,
                          fontSize: 17,
                        ),
                      ),
                      const Icon(Icons.add_card, color: smGreen),
                    ],
                  ),
                  const SizedBox(height: 10),
                  Row(
                    mainAxisAlignment: MainAxisAlignment.spaceBetween,
                    children: [
                      const Text('Available balance'),
                      Text(
                        _money(wallet['available_balance']),
                        style: const TextStyle(
                          color: smGreen,
                          fontWeight: FontWeight.bold,
                          fontSize: 20,
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 6),
                  Row(
                    mainAxisAlignment: MainAxisAlignment.spaceBetween,
                    children: [
                      const Text(
                        'Total balance',
                        style: TextStyle(color: smMuted),
                      ),
                      Text(_money(wallet['balance'])),
                    ],
                  ),
                  Row(
                    mainAxisAlignment: MainAxisAlignment.spaceBetween,
                    children: [
                      const Text(
                        'Reserved for upcoming meals',
                        style: TextStyle(color: smMuted),
                      ),
                      Text(_money(wallet['reserved_balance'])),
                    ],
                  ),
                  const SizedBox(height: 8),
                  const Text(
                    'Tap here to request a top-up',
                    style: TextStyle(
                      color: smGreen,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                ],
              ),
            ),
          ),
          if (walletTopupRequests.isNotEmpty) ...[
            const SizedBox(height: 12),
            InfoCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Text(
                    'Latest top-up',
                    style: TextStyle(fontWeight: FontWeight.bold),
                  ),
                  const SizedBox(height: 8),
                  ...walletTopupRequests.take(1).map((request) {
                    final status =
                        request['status']?.toString().toLowerCase() ??
                            'pending';
                    final amount = _money(request['amount']);
                    final method =
                        request['payment_method']?.toString() ?? '';
                    final requestDate =
                        request['created_at']?.toString() ?? '';
                    final dateLabel = requestDate.length >= 10
                        ? requestDate.substring(0, 10)
                        : requestDate;
                    final statusLabel = status.isEmpty
                        ? 'Pending'
                        : status[0].toUpperCase() + status.substring(1);
                    final reference =
                        request['transaction_id']?.toString() ?? '';
                    final reviewNote =
                        request['review_note']?.toString() ?? '';

                    return Padding(
                      padding: const EdgeInsets.symmetric(vertical: 7),
                      child: Row(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  '$amount · ${method.toUpperCase()}',
                                  style: const TextStyle(
                                    fontWeight: FontWeight.w600,
                                  ),
                                ),
                                Text(
                                  dateLabel,
                                  style: const TextStyle(
                                    color: smMuted,
                                    fontSize: 12,
                                  ),
                                ),
                                if (reference.isNotEmpty)
                                  Text(
                                    'Reference: $reference',
                                    style: const TextStyle(
                                      color: smMuted,
                                      fontSize: 12,
                                    ),
                                  ),
                                if (reviewNote.isNotEmpty)
                                  Text(
                                    reviewNote,
                                    style: const TextStyle(
                                      color: smMuted,
                                      fontSize: 12,
                                    ),
                                  ),
                              ],
                            ),
                          ),
                          Text(
                            statusLabel,
                            style: TextStyle(
                              fontWeight: FontWeight.bold,
                              color: status == 'approved'
                                  ? smGreen
                                  : status == 'rejected'
                                      ? Colors.red
                                      : const Color(0xFF9A6A16),
                            ),
                          ),
                        ],
                      ),
                    );
                  }),
                ],
              ),
            ),
          ],
          const SizedBox(height: 12),

          // Date selector
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              IconButton(
                onPressed: () => _changeDate(-1),
                icon: const Icon(Icons.chevron_left),
              ),
              Expanded(
                child: TextButton(
                  onPressed: _pickDate,
                  child: Text(
                    _displayDate(date),
                    textAlign: TextAlign.center,
                    style: const TextStyle(
                      color: smInk,
                      fontWeight: FontWeight.bold,
                    ),
                  ),
                ),
              ),
              IconButton(
                onPressed: () => _changeDate(1),
                icon: const Icon(Icons.chevron_right),
              ),
            ],
          ),

          const SizedBox(height: 8),

          // Deadline information
          InfoCard(
            color: const Color(0xFFFFF1D9),
            child: Text(
              'Submit your meal plan for ${_displayDate(date)} '
              'by 9:00 PM on '
              '${_displayDate(date.subtract(const Duration(days: 1)))}. '
              'After the deadline, this date is locked. Contact your manager '
              'for changes.',
              style: const TextStyle(
                color: Color(0xFF755221),
              ),
            ),
          ),

          if (_hasUnreservedSelections) ...[
            const SizedBox(height: 12),
            InfoCard(
              color: const Color(0xFFFFF1D9),
              child: const Text(
                'One or more saved choices do not have wallet funds reserved yet. '
                'Save this meal plan again to reserve the required amount.',
                style: TextStyle(color: Color(0xFF755221)),
              ),
            ),
          ],

          const SizedBox(height: 16),

          // Breakfast
          _mealToggle(
            'Breakfast',
            _menuItemText('breakfast'),
            '07:00 – 09:00',
            _mealPrice('breakfast'),
            breakfast,
            (value) => setState(() => breakfast = value),
          ),

          const SizedBox(height: 10),

          // Lunch
          _mealToggle(
            'Lunch',
            _menuItemText('lunch'),
            '12:30 – 14:00',
            _mealPrice('lunch'),
            lunch,
            (value) => setState(() => lunch = value),
          ),

          const SizedBox(height: 10),

          // Dinner
          _mealToggle(
            'Dinner',
            _menuItemText('dinner'),
            '19:00 – 21:00',
            _mealPrice('dinner'),
            dinner,
            (value) => setState(() => dinner = value),
          ),

          const SizedBox(height: 14),

          InfoCard(
            child: Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                const Expanded(
                  child: Text(
                    'Estimated price for selected meals',
                    style: TextStyle(fontWeight: FontWeight.w600),
                  ),
                ),
                Text(
                  _money(_selectedMealCost),
                  style: const TextStyle(
                    color: smGreen,
                    fontWeight: FontWeight.bold,
                    fontSize: 18,
                  ),
                ),
              ],
            ),
          ),

          const SizedBox(height: 16),

          const Text(
            'Turn ON the meals you want to eat. Turn OFF the meals '
            'you want to skip. Your choices help the kitchen prepare '
            'the correct amount of food.',
            style: TextStyle(color: smMuted),
          ),

          const SizedBox(height: 20),

          // Save button
          FilledButton(
            onPressed: saving ? null : _savePlan,
            child: saving
                ? const SizedBox(
                    height: 20,
                    width: 20,
                    child: CircularProgressIndicator(
                      strokeWidth: 2,
                      color: Colors.white,
                    ),
                  )
                : const Text('Save meal plan'),
          ),

          const SizedBox(height: 12),

          const Text(
            'Your saved choices are loaded automatically when you '
            'select a date. Funds are reserved when you save. Only meals '
            'confirmed as served by the manager are charged.',
            textAlign: TextAlign.center,
            style: TextStyle(color: smMuted),
          ),

          _mealHistorySection(),
        ],
      ),
    );
  }

  Widget _mealToggle(
    String name,
    String menuItem,
    String time,
    double price,
    bool value,
    ValueChanged<bool> onChanged,
  ) {
    return InfoCard(
      child: Row(
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  name,
                  style: const TextStyle(
                    fontWeight: FontWeight.bold,
                    fontSize: 17,
                  ),
                ),
                const SizedBox(height: 3),
                Text(
                  menuItem,
                  style: const TextStyle(
                    color: smGreen,
                    fontSize: 14,
                    fontWeight: FontWeight.w600,
                  ),
                  maxLines: 3,
                  overflow: TextOverflow.ellipsis,
                ),
                const SizedBox(height: 3),
                Text(
                  '$time · ${_money(price)}',
                  style: const TextStyle(color: smMuted),
                ),
              ],
            ),
          ),
          Switch(
            value: value,
            activeThumbColor: smGreen,
            onChanged: saving ? null : onChanged,
          ),
        ],
      ),
    );
  }
}

class BillsPage extends StatefulWidget {
  final Map<String, dynamic>? membership;

  const BillsPage({
    super.key,
    required this.membership,
  });

  @override
  State<BillsPage> createState() => _BillsPageState();
}

class _BillsPageState extends State<BillsPage> {
  List<Map<String, dynamic>> expenses = [];
  List<Map<String, dynamic>> payments = [];

  bool loading = true;
  bool submitting = false;

  String? errorMessage;
  String method = 'bKash';

  final transaction = TextEditingController();

  String get currentMonth {
    final now = DateTime.now();

    return '${now.year}-${now.month.toString().padLeft(2, '0')}';
  }

  String get previousMonth {
    final now = DateTime.now();
    final previous = DateTime(now.year, now.month - 1);

    return '${previous.year}-${previous.month.toString().padLeft(2, '0')}';
  }

  @override
  void initState() {
    super.initState();
    _loadBills();
  }

  @override
  void dispose() {
    transaction.dispose();
    super.dispose();
  }

  double _number(dynamic value) {
    return double.tryParse(value?.toString() ?? '') ?? 0;
  }

  String _money(dynamic value) {
    return '৳${_number(value).toStringAsFixed(2)}';
  }

  void _message(String text) {
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text(text)),
    );
  }

  Future<void> _loadBills() async {
    if (widget.membership == null) {
      setState(() {
        loading = false;
        expenses = [];
        payments = [];
      });
      return;
    }

    setState(() {
      loading = true;
      errorMessage = null;
    });

    try {
      final results = await Future.wait([
        smartMessApi.get('/expenses'),
        smartMessApi.get('/expense-payments'),
      ]);

      final expenseRecords = results[0]['expenses'] as List? ?? [];
      final paymentRecords = results[1]['payments'] as List? ?? [];

      if (!mounted) return;

      setState(() {
        expenses = expenseRecords
            .map((item) => Map<String, dynamic>.from(item as Map))
            .toList();

        payments = paymentRecords
            .map((item) => Map<String, dynamic>.from(item as Map))
            .toList();

        loading = false;
      });
    } catch (error) {
      if (!mounted) return;

      setState(() {
        loading = false;
        errorMessage = error.toString();
      });
    }
  }

  double get currentTotal {
    return expenses
        .where((expense) => expense['bill_month'] == currentMonth)
        .fold<double>(
          0,
          (sum, expense) => sum + _number(expense['my_share']),
        );
  }

  List<Map<String, dynamic>> get currentMonthPayments {
    return payments.where((p) => p['bill_month'] == currentMonth).toList();
  }

  double get currentPaid {
    return currentMonthPayments
        .where(
          (p) => p['status']?.toString().toLowerCase() == 'approved',
        )
        .fold<double>(
          0,
          (sum, p) => sum + _number(p['amount']),
        );
  }

  bool get hasPendingPayment {
    return currentMonthPayments.any(
      (p) => p['status']?.toString().toLowerCase() == 'submitted',
    );
  }

  double get currentOutstanding {
    final remaining = currentTotal - currentPaid;
    return remaining > 0 ? remaining : 0;
  }

  Future<void> _submitPayment() async {
    if (widget.membership == null) {
      _message('Join a mess first.');
      return;
    }

    if (currentTotal <= 0) {
      _message('There are no shared bills for this month.');
      return;
    }

    if (currentOutstanding <= 0) {
      _message('All shared bills for this month are paid.');
      return;
    }

    if (hasPendingPayment) {
      _message(
        'A payment is already awaiting manager approval.',
      );
      return;
    }

    if (transaction.text.trim().isEmpty) {
      _message('Enter your transaction ID or cash reference.');
      return;
    }

    setState(() {
      submitting = true;
    });

    try {
      final result = await smartMessApi.post(
        '/expense-payments',
        {
          'bill_month': currentMonth,
          'method': method,
          'transaction_id': transaction.text.trim(),
        },
      );

      transaction.clear();

      await _loadBills();

      if (!mounted) return;

      _message(
        'Payment of ${_money(result['amount'])} submitted successfully.',
      );
    } catch (error) {
      if (!mounted) return;

      _message('Payment submission failed: $error');
    } finally {
      if (mounted) {
        setState(() {
          submitting = false;
        });
      }
    }
  }

  Color _statusColor(String status) {
    switch (status.toLowerCase()) {
      case 'approved':
        return const Color(0xFFDDF2E8);
      case 'rejected':
        return const Color(0xFFFFE1E1);
      default:
        return const Color(0xFFFFEBCB);
    }
  }

  String _statusLabel(String status) {
    switch (status.toLowerCase()) {
      case 'approved':
        return 'Paid';
      case 'rejected':
        return 'Rejected';
      default:
        return 'Pending approval';
    }
  }

  String _formatPaymentDate(dynamic value) {
    final raw = value?.toString() ?? '';
    if (raw.isEmpty) return 'Date unavailable';

    final parsed = DateTime.tryParse(raw.replaceFirst(' ', 'T'));
    if (parsed == null) return raw;

    return '${parsed.day} ${_month(parsed.month)} ${parsed.year}';
  }

  Widget _paymentHistoryCard({
    required String month,
    required String heading,
  }) {
    final monthDate = DateTime.tryParse('$month-01');
    final monthLabel = monthDate == null
        ? month
        : '${_month(monthDate.month)} ${monthDate.year}';
    final monthPayments =
        payments.where((payment) => payment['bill_month'] == month).toList();

    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: InfoCard(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              '$heading · $monthLabel',
              style: const TextStyle(
                fontWeight: FontWeight.bold,
                fontSize: 15,
              ),
            ),
            const SizedBox(height: 10),
            if (monthPayments.isEmpty)
              const Text(
                'No payment history for this month.',
                style: TextStyle(color: smMuted),
              )
            else
              ...List.generate(monthPayments.length, (index) {
                final payment = monthPayments[index];
                final paymentStatus =
                    payment['status']?.toString() ?? 'submitted';

                return Column(
                  children: [
                    if (index > 0) const Divider(height: 18),
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                _money(payment['amount']),
                                style: const TextStyle(
                                  fontWeight: FontWeight.bold,
                                  fontSize: 16,
                                ),
                              ),
                              const SizedBox(height: 3),
                              Text(
                                '${_formatPaymentDate(payment['created_at'])} · '
                                '${payment['method']?.toString() ?? '—'}',
                                style: const TextStyle(
                                  color: smMuted,
                                  fontSize: 12,
                                ),
                              ),
                              const SizedBox(height: 3),
                              Text(
                                'Reference: ${payment['transaction_id']?.toString() ?? '—'}',
                                style: const TextStyle(
                                  color: smMuted,
                                  fontSize: 12,
                                ),
                              ),
                            ],
                          ),
                        ),
                        const SizedBox(width: 8),
                        StatusPill(
                          _statusLabel(paymentStatus),
                          color: _statusColor(paymentStatus),
                        ),
                      ],
                    ),
                  ],
                );
              }),
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    if (widget.membership == null) {
      return const Padding(
        padding: EdgeInsets.all(18),
        child: InfoCard(
          child: Text('Join a mess to view and pay shared bills.'),
        ),
      );
    }

    final monthExpenses = expenses
        .where((expense) => expense['bill_month'] == currentMonth)
        .toList();

    final alreadyPending = hasPendingPayment;
    final fullyPaid = currentOutstanding <= 0;

    return RefreshIndicator(
      onRefresh: _loadBills,
      child: ListView(
        padding: const EdgeInsets.all(18),
        children: [
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              const Text(
                'Shared bills',
                style: TextStyle(
                  fontSize: 19,
                  fontWeight: FontWeight.bold,
                ),
              ),
              IconButton(
                onPressed: loading ? null : _loadBills,
                icon: const Icon(Icons.refresh),
              ),
            ],
          ),
          if (loading)
            const Center(
              child: Padding(
                padding: EdgeInsets.all(25),
                child: CircularProgressIndicator(),
              ),
            )
          else if (errorMessage != null)
            InfoCard(
              child: Text(
                'Could not load bills: $errorMessage',
                style: const TextStyle(color: Colors.red),
              ),
            )
          else ...[
            if (monthExpenses.isEmpty)
              const InfoCard(
                child: Text('No shared expenses for this month yet.'),
              )
            else ...[
              InfoCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      'Current month shared bills · $currentMonth',
                      style: const TextStyle(
                        fontWeight: FontWeight.bold,
                        fontSize: 16,
                      ),
                    ),
                    const SizedBox(height: 8),
                    SingleChildScrollView(
                      scrollDirection: Axis.horizontal,
                      child: DataTable(
                        columnSpacing: 22,
                        horizontalMargin: 8,
                        columns: const [
                          DataColumn(label: Text('Bill')),
                          DataColumn(label: Text('Total bill')),
                          DataColumn(label: Text('Sharing area')),
                          DataColumn(label: Text('Your share')),
                        ],
                        rows: monthExpenses.map((expense) {
                          return DataRow(
                            cells: [
                              DataCell(
                                SizedBox(
                                  width: 100,
                                  child: Text(
                                    expense['expense_type']?.toString() ?? 'Other',
                                    maxLines: 2,
                                    overflow: TextOverflow.ellipsis,
                                  ),
                                ),
                              ),
                              DataCell(Text(_money(expense['amount']))),
                              DataCell(
                                SizedBox(
                                  width: 130,
                                  child: Text(
                                    expense['scope_label']?.toString() ?? 'Whole mess',
                                    maxLines: 2,
                                    overflow: TextOverflow.ellipsis,
                                  ),
                                ),
                              ),
                              DataCell(Text(_money(expense['my_share']))),
                            ],
                          );
                        }).toList(),
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 10),
              InfoCard(
                color: const Color(0xFF0D352B),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      'Shared bills · $currentMonth',
                      style: const TextStyle(color: Colors.white70),
                    ),
                    const SizedBox(height: 8),
                    const Text(
                      'Total bill share',
                      style: TextStyle(color: Colors.white70),
                    ),
                    Text(
                      _money(currentTotal),
                      style: const TextStyle(
                        fontSize: 28,
                        fontWeight: FontWeight.bold,
                        color: Colors.white,
                      ),
                    ),
                    const Divider(color: Colors.white38, height: 24),
                    Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        const Text(
                          'Already paid',
                          style: TextStyle(color: Colors.white70),
                        ),
                        Text(
                          _money(currentPaid),
                          style: const TextStyle(
                            color: Colors.white,
                            fontWeight: FontWeight.bold,
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 8),
                    Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        const Text(
                          'Remaining amount',
                          style: TextStyle(color: Colors.white70),
                        ),
                        Text(
                          _money(currentOutstanding),
                          style: const TextStyle(
                            color: Colors.white,
                            fontWeight: FontWeight.bold,
                            fontSize: 19,
                          ),
                        ),
                      ],
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 22),
              const Text(
                'Pay shared bills',
                style: TextStyle(
                  fontSize: 19,
                  fontWeight: FontWeight.bold,
                ),
              ),
              const SizedBox(height: 12),
              if (fullyPaid)
                const InfoCard(
                  child: Row(
                    children: [
                      Icon(Icons.check_circle, color: smGreen),
                      SizedBox(width: 10),
                      Expanded(
                        child: Text(
                          'All shared bills for this month have been paid.',
                          style: TextStyle(fontWeight: FontWeight.bold),
                        ),
                      ),
                      StatusPill(
                        'Paid',
                        color: Color(0xFFDDF2E8),
                      ),
                    ],
                  ),
                )
              else if (alreadyPending)
                const InfoCard(
                  child: Row(
                    children: [
                      Icon(Icons.hourglass_top, color: Colors.orange),
                      SizedBox(width: 10),
                      Expanded(
                        child: Text(
                          'Your latest payment is waiting for manager approval.',
                        ),
                      ),
                      StatusPill(
                        'Pending',
                        color: Color(0xFFFFEBCB),
                      ),
                    ],
                  ),
                )
              else ...[
                Text(
                  currentPaid > 0
                      ? 'You have already paid ${_money(currentPaid)}. '
                          'Submit the remaining ${_money(currentOutstanding)}.'
                      : 'Select a payment method and submit your transaction reference.',
                  style: const TextStyle(color: smMuted),
                ),
                const SizedBox(height: 12),
                DropdownButtonFormField<String>(
                  initialValue: method,
                  decoration: const InputDecoration(
                    labelText: 'Payment method',
                  ),
                  items: const [
                    'bKash',
                    'Nagad',
                    'Rocket',
                    'Cash',
                  ].map((value) {
                    return DropdownMenuItem(
                      value: value,
                      child: Text(value),
                    );
                  }).toList(),
                  onChanged: (value) {
                    if (value != null) {
                      setState(() {
                        method = value;
                      });
                    }
                  },
                ),
                const SizedBox(height: 12),
                TextField(
                  controller: transaction,
                  decoration: InputDecoration(
                    labelText: method == 'Cash'
                        ? 'Cash receipt/reference'
                        : 'Transaction ID',
                    hintText: 'Enter your payment reference',
                  ),
                ),
                const SizedBox(height: 14),
                FilledButton(
                  onPressed: submitting || currentOutstanding <= 0
                      ? null
                      : _submitPayment,
                  child: Text(
                    submitting
                        ? 'Submitting...'
                        : 'Pay remaining ${_money(currentOutstanding)}',
                  ),
                ),
              ],
            ],
            const SizedBox(height: 24),
            const Text(
              'Shared bill payment history',
              style: TextStyle(
                fontSize: 18,
                fontWeight: FontWeight.bold,
              ),
            ),
            const SizedBox(height: 10),
            _paymentHistoryCard(
              month: currentMonth,
              heading: 'Current month',
            ),
            _paymentHistoryCard(
              month: previousMonth,
              heading: 'Last month',
            ),
          ],
        ],
      ),
    );
  }
}

class RentPage extends StatefulWidget {
  final Map<String, dynamic>? membership;

  const RentPage({
    super.key,
    required this.membership,
  });

  @override
  State<RentPage> createState() => _RentPageState();
}

class _RentPageState extends State<RentPage> {
  String method = 'bKash';

  final transaction = TextEditingController();

  List<Map<String, dynamic>> payments = [];

  bool loading = true;
  bool submitting = false;

  String? errorMessage;

  double get monthlyRent {
    return double.tryParse(
          widget.membership?['monthly_rent']?.toString() ?? '0',
        ) ??
        0;
  }

  String get billMonth {
    final now = DateTime.now();

    return '${now.year}-${now.month.toString().padLeft(2, '0')}';
  }

  String get displayMonth {
    final now = DateTime.now();

    const months = [
      'January',
      'February',
      'March',
      'April',
      'May',
      'June',
      'July',
      'August',
      'September',
      'October',
      'November',
      'December'
    ];

    return '${months[now.month - 1]} ${now.year}';
  }

  @override
  void initState() {
    super.initState();
    _loadPayments();
  }

  @override
  void dispose() {
    transaction.dispose();
    super.dispose();
  }

  Future<void> _loadPayments() async {
    if (widget.membership == null) {
      setState(() {
        loading = false;
        payments = [];
      });
      return;
    }

    setState(() {
      loading = true;
      errorMessage = null;
    });

    try {
      final result = await smartMessApi.get('/rent-payments');

      final records = (result['payments'] as List? ?? []);

      if (!mounted) return;

      setState(() {
        payments = records
            .map((item) => Map<String, dynamic>.from(item as Map))
            .toList();

        loading = false;
      });
    } catch (error) {
      if (!mounted) return;

      setState(() {
        loading = false;
        errorMessage = error.toString();
      });
    }
  }

  Future<void> _submitPayment() async {
    if (widget.membership == null) {
      _showMessage('Join a mess first.');
      return;
    }

    if (monthlyRent <= 0) {
      _showMessage('Your manager has not assigned your rent yet.');
      return;
    }

    if (transaction.text.trim().isEmpty) {
      _showMessage('Enter your transaction ID or cash reference.');
      return;
    }

    final alreadySubmitted = payments.any((payment) {
      final sameMonth = payment['bill_month'] == billMonth;

      final status = payment['status']?.toString().toLowerCase();

      return sameMonth && (status == 'submitted' || status == 'approved');
    });

    if (alreadySubmitted) {
      _showMessage(
        'A payment for this month is already submitted or approved.',
      );
      return;
    }

    setState(() {
      submitting = true;
    });

    try {
      await smartMessApi.post('/rent-payments', {
        'bill_month': billMonth,
        'amount': monthlyRent,
        'method': method,
        'transaction_id': transaction.text.trim(),
      });

      transaction.clear();

      await _loadPayments();

      if (!mounted) return;

      _showMessage(
        'Rent payment submitted. Waiting for manager approval.',
      );
    } catch (error) {
      if (!mounted) return;

      _showMessage('Rent payment failed: $error');
    } finally {
      if (mounted) {
        setState(() {
          submitting = false;
        });
      }
    }
  }

  void _showMessage(String message) {
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text(message)),
    );
  }

  String _statusLabel(String status) {
    switch (status.toLowerCase()) {
      case 'approved':
        return 'Approved';
      case 'rejected':
        return 'Rejected';
      default:
        return 'Submitted';
    }
  }

  Color _statusColor(String status) {
    switch (status.toLowerCase()) {
      case 'approved':
        return const Color(0xFFDDF2E8);
      case 'rejected':
        return const Color(0xFFFFE1E1);
      default:
        return const Color(0xFFFFEBCB);
    }
  }

  @override
  Widget build(BuildContext context) {
    if (widget.membership == null) {
      return const Center(
        child: Padding(
          padding: EdgeInsets.all(24),
          child: InfoCard(
            child: Text(
              'You have not joined a mess yet. Join a mess before viewing rent.',
              style: TextStyle(color: smMuted),
            ),
          ),
        ),
      );
    }

    final submittedThisMonth = payments.any((payment) =>
        payment['bill_month'] == billMonth &&
        payment['status']?.toString().toLowerCase() == 'submitted');

    final approvedThisMonth = payments.any((payment) =>
        payment['bill_month'] == billMonth &&
        payment['status']?.toString().toLowerCase() == 'approved');

    return ListView(
      padding: const EdgeInsets.all(18),
      children: [
        InfoCard(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                '$displayMonth · Monthly rent',
                style: const TextStyle(color: smMuted),
              ),
              const SizedBox(height: 5),
              Text(
                '৳${monthlyRent.toStringAsFixed(0)}',
                style: const TextStyle(
                  fontSize: 29,
                  fontWeight: FontWeight.bold,
                ),
              ),
              const SizedBox(height: 10),
              StatusPill(
                approvedThisMonth
                    ? 'Paid'
                    : submittedThisMonth
                        ? 'Pending approval'
                        : 'Unpaid',
                color: approvedThisMonth
                    ? const Color(0xFFDDF2E8)
                    : submittedThisMonth
                        ? const Color(0xFFFFEBCB)
                        : const Color(0xFFFFEBCB),
              ),
            ],
          ),
        ),
        const SizedBox(height: 20),
        const Text(
          'Submit rent payment',
          style: TextStyle(
            fontWeight: FontWeight.bold,
            fontSize: 18,
          ),
        ),
        const SizedBox(height: 10),
        DropdownButtonFormField<String>(
          initialValue: method,
          decoration: const InputDecoration(
            labelText: 'Payment method',
          ),
          items: const [
            'bKash',
            'Nagad',
            'Rocket',
            'Cash',
          ].map((value) {
            return DropdownMenuItem(
              value: value,
              child: Text(value),
            );
          }).toList(),
          onChanged: (value) {
            if (value != null) {
              setState(() {
                method = value;
              });
            }
          },
        ),
        const SizedBox(height: 12),
        TextField(
          controller: transaction,
          decoration: InputDecoration(
            labelText:
                method == 'Cash' ? 'Cash receipt/reference' : 'Transaction ID',
          ),
        ),
        const SizedBox(height: 14),
        FilledButton(
          onPressed: submitting || submittedThisMonth || approvedThisMonth
              ? null
              : _submitPayment,
          child: Text(
            submitting
                ? 'Submitting...'
                : approvedThisMonth
                    ? 'Already paid'
                    : submittedThisMonth
                        ? 'Payment pending'
                        : 'Submit payment',
          ),
        ),
        const SizedBox(height: 10),
        const Text(
          'Your manager will verify your payment. The status will change after approval.',
          style: TextStyle(color: smMuted),
        ),
        const SizedBox(height: 24),
        Row(
          mainAxisAlignment: MainAxisAlignment.spaceBetween,
          children: [
            const Text(
              'Payment history',
              style: TextStyle(
                fontWeight: FontWeight.bold,
                fontSize: 18,
              ),
            ),
            IconButton(
              onPressed: loading ? null : _loadPayments,
              icon: const Icon(Icons.refresh),
            ),
          ],
        ),
        if (loading)
          const Center(
            child: Padding(
              padding: EdgeInsets.all(20),
              child: CircularProgressIndicator(),
            ),
          )
        else if (errorMessage != null)
          Text(
            'Could not load payments: $errorMessage',
            style: const TextStyle(color: Colors.red),
          )
        else if (payments.isEmpty)
          const InfoCard(
            child: Text(
              'No payment history available yet.',
              style: TextStyle(color: smMuted),
            ),
          )
        else
          ...payments.map((payment) {
            final status = payment['status']?.toString() ?? 'submitted';
            final month = payment['bill_month']?.toString() ?? '';
            final amount = payment['amount'] ?? 0;
            final paymentMethod = payment['method'] ?? '';

            return Padding(
              padding: const EdgeInsets.only(bottom: 9),
              child: InfoCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        Expanded(
                          child: Text(
                            month,
                            style: const TextStyle(
                              fontWeight: FontWeight.bold,
                            ),
                          ),
                        ),
                        StatusPill(
                          _statusLabel(status),
                          color: _statusColor(status),
                        ),
                      ],
                    ),
                    const SizedBox(height: 8),
                    MenuLine(
                      'Amount',
                      '৳${amount.toString()}',
                    ),
                    MenuLine(
                      'Method',
                      paymentMethod.toString(),
                    ),
                    MenuLine(
                      'Transaction ID',
                      payment['transaction_id']?.toString() ?? '—',
                    ),
                  ],
                ),
              ),
            );
          }),
      ],
    );
  }
}

class CleaningDutyPage extends StatefulWidget {
  final Map<String, dynamic>? membership;

  const CleaningDutyPage({
    super.key,
    this.membership,
  });

  @override
  State<CleaningDutyPage> createState() => _CleaningDutyPageState();
}

class _CleaningDutyPageState extends State<CleaningDutyPage> {
  List<Map<String, dynamic>> duties = [];
  final Set<int> _completingDutyIds = {};

  bool loading = true;
  String? errorMessage;

  static const List<String> _months = [
    'January',
    'February',
    'March',
    'April',
    'May',
    'June',
    'July',
    'August',
    'September',
    'October',
    'November',
    'December',
  ];

  String get _currentMonthLabel {
    final now = DateTime.now();
    return '${_months[now.month - 1]} ${now.year}';
  }

  @override
  void initState() {
    super.initState();
    _loadDuties();
  }

  Future<void> _loadDuties({bool showLoader = true}) async {
    if (showLoader) {
      setState(() {
        loading = true;
        errorMessage = null;
      });
    }

    try {
      final result = await smartMessApi.get('/cleaning-duties');

      final loadedDuties = (result['duties'] as List? ?? [])
          .map((item) => Map<String, dynamic>.from(item as Map))
          .toList();

      loadedDuties.sort((a, b) {
        return a['duty_date'].toString().compareTo(b['duty_date'].toString());
      });

      if (!mounted) return;

      setState(() {
        duties = loadedDuties;
        loading = false;
        errorMessage = null;
      });
    } catch (error) {
      if (!mounted) return;

      setState(() {
        loading = false;
        errorMessage = error.toString();
      });
    }
  }

  String _formatDate(dynamic value) {
    final date = DateTime.tryParse(value?.toString() ?? '');

    if (date == null) return 'Date unavailable';

    const weekdays = [
      'Monday',
      'Tuesday',
      'Wednesday',
      'Thursday',
      'Friday',
      'Saturday',
      'Sunday',
    ];

    return '${weekdays[date.weekday - 1]}, '
        '${date.day} ${_months[date.month - 1]} ${date.year}';
  }

  bool _isCompleted(Map<String, dynamic> duty) {
    final completedAt = duty['completed_at'];
    return completedAt != null && completedAt.toString().trim().isNotEmpty;
  }

  int? _dutyId(Map<String, dynamic> duty) {
    return int.tryParse(duty['id']?.toString() ?? '');
  }

  Future<void> _markDutyCompleted(Map<String, dynamic> duty) async {
    final dutyId = _dutyId(duty);
    if (dutyId == null ||
        _isCompleted(duty) ||
        _completingDutyIds.contains(dutyId)) {
      return;
    }

    setState(() {
      _completingDutyIds.add(dutyId);
    });

    try {
      final result = await smartMessApi.post(
        '/cleaning-duties/$dutyId/complete',
        {},
      );

      if (!mounted) return;

      setState(() {
        final index = duties.indexWhere(
          (item) => _dutyId(item) == dutyId,
        );
        if (index >= 0) {
          duties[index]['completed_at'] = result['completed_at'] ??
              DateTime.now().toIso8601String();
        }
        _completingDutyIds.remove(dutyId);
      });

      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text('Cleaning duty marked as completed.'),
        ),
      );
    } catch (error) {
      if (!mounted) return;

      setState(() {
        _completingDutyIds.remove(dutyId);
      });

      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text('Could not update cleaning duty: $error'),
        ),
      );
    }
  }

  Widget _dutyCard(Map<String, dynamic> duty) {
    final completed = _isCompleted(duty);
    final dutyId = _dutyId(duty);
    final updating = dutyId != null && _completingDutyIds.contains(dutyId);

    return Card(
      color: completed ? const Color(0xFFEAF5EF) : null,
      margin: const EdgeInsets.only(bottom: 10),
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.center,
          children: [
            Container(
              padding: const EdgeInsets.all(11),
              decoration: BoxDecoration(
                color: smGreen.withValues(alpha: 0.10),
                borderRadius: BorderRadius.circular(12),
              ),
              child: const Icon(
                Icons.cleaning_services_outlined,
                color: smGreen,
              ),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    duty['duty_name']?.toString() ?? 'Cleaning duty',
                    style: const TextStyle(
                      fontWeight: FontWeight.bold,
                      fontSize: 16,
                    ),
                  ),
                  const SizedBox(height: 5),
                  Text(
                    _formatDate(duty['duty_date']),
                    style: const TextStyle(
                      color: smMuted,
                      fontSize: 13,
                    ),
                  ),
                  const SizedBox(height: 5),
                  Text(
                    'Area: ${duty['scope_label']?.toString() ?? 'Whole mess'}',
                    style: const TextStyle(
                      color: smGreen,
                      fontSize: 13,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                  const SizedBox(height: 8),
                  StatusPill(
                    completed ? 'Completed' : 'Pending',
                    color: completed
                        ? const Color(0xFFDDF2E8)
                        : const Color(0xFFFFF0D4),
                  ),
                ],
              ),
            ),
            const SizedBox(width: 8),
            Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Checkbox(
                  value: completed,
                  activeColor: smGreen,
                  onChanged: completed || updating || dutyId == null
                      ? null
                      : (checked) {
                          if (checked == true) {
                            _markDutyCompleted(duty);
                          }
                        },
                ),
                Text(
                  updating
                      ? 'Saving'
                      : completed
                          ? 'Done'
                          : 'Mark done',
                  style: const TextStyle(
                    color: smMuted,
                    fontSize: 11,
                    fontWeight: FontWeight.w600,
                  ),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    if (widget.membership == null) {
      return const Center(
        child: Padding(
          padding: EdgeInsets.all(24),
          child: Text(
            'Join a mess to view your cleaning duties.',
            textAlign: TextAlign.center,
          ),
        ),
      );
    }

    if (loading) {
      return const Center(
        child: CircularProgressIndicator(
          color: smGreen,
        ),
      );
    }

    if (errorMessage != null) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Icon(
                Icons.error_outline,
                color: Colors.red,
                size: 40,
              ),
              const SizedBox(height: 12),
              Text(
                errorMessage!,
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 14),
              FilledButton(
                onPressed: () => _loadDuties(),
                child: const Text('Try again'),
              ),
            ],
          ),
        ),
      );
    }

    final completedCount = duties.where(_isCompleted).length;
    final pendingCount = duties.length - completedCount;

    return RefreshIndicator(
      color: smGreen,
      onRefresh: () => _loadDuties(showLoader: false),
      child: ListView(
        padding: const EdgeInsets.all(18),
        children: [
          InfoCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text(
                  'Your cleaning duties',
                  style: TextStyle(
                    fontWeight: FontWeight.bold,
                    fontSize: 18,
                  ),
                ),
                const SizedBox(height: 6),
                Text(
                  _currentMonthLabel,
                  style: const TextStyle(
                    color: smGreen,
                    fontWeight: FontWeight.w600,
                  ),
                ),
                const SizedBox(height: 6),
                const Text(
                  'Only your assigned duties for the current month are shown here.',
                  style: TextStyle(color: smMuted),
                ),
                const SizedBox(height: 14),
                Row(
                  children: [
                    Expanded(
                      child: Text(
                        'Completed: $completedCount / ${duties.length}',
                        style: const TextStyle(
                          fontWeight: FontWeight.w600,
                        ),
                      ),
                    ),
                    Text(
                      'Pending: $pendingCount',
                      style: const TextStyle(
                        color: smMuted,
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                  ],
                ),
              ],
            ),
          ),
          const SizedBox(height: 18),
          if (duties.isEmpty)
            const InfoCard(
              child: Column(
                children: [
                  Icon(
                    Icons.event_available,
                    size: 38,
                    color: smMuted,
                  ),
                  SizedBox(height: 10),
                  Text(
                    'No duties assigned this month.',
                    style: TextStyle(
                      fontWeight: FontWeight.bold,
                    ),
                  ),
                  SizedBox(height: 5),
                  Text(
                    'Your manager will assign your cleaning duties here.',
                    textAlign: TextAlign.center,
                    style: TextStyle(color: smMuted),
                  ),
                ],
              ),
            )
          else
            ...duties.map(_dutyCard),
          const SizedBox(height: 12),
          OutlinedButton.icon(
            onPressed: () => _loadDuties(),
            icon: const Icon(Icons.refresh),
            label: const Text('Refresh duties'),
          ),
        ],
      ),
    );
  }
}

class MovementHistoryPage extends StatefulWidget {
  const MovementHistoryPage({super.key});

  @override
  State<MovementHistoryPage> createState() => _MovementHistoryPageState();
}

class _MovementHistoryPageState extends State<MovementHistoryPage> {
  bool loading = true;
  String? errorMessage;

  List<Map<String, dynamic>> records = [];

  @override
  void initState() {
    super.initState();
    _loadHistory();
  }

  Future<void> _loadHistory() async {
    setState(() {
      loading = true;
      errorMessage = null;
    });

    try {
      final response = await smartMessApi.get('/gate-events');

      final data = response['records'] as List? ?? [];

      if (!mounted) return;

      setState(() {
        records =
            data.map((item) => Map<String, dynamic>.from(item as Map)).toList();
        loading = false;
      });
    } catch (error) {
      if (!mounted) return;

      setState(() {
        errorMessage = error.toString();
        loading = false;
      });
    }
  }

  String _eventType(Map<String, dynamic> record) {
    return (record['event_type'] ?? '').toString().toUpperCase();
  }

  DateTime? _parseDate(dynamic value) {
    if (value == null) return null;

    final raw = value.toString().replaceFirst(' ', 'T');
    return DateTime.tryParse(raw);
  }

  String _formatDate(dynamic value) {
    final date = _parseDate(value);

    if (date == null) return 'Date unavailable';

    const months = [
      'Jan',
      'Feb',
      'Mar',
      'Apr',
      'May',
      'Jun',
      'Jul',
      'Aug',
      'Sep',
      'Oct',
      'Nov',
      'Dec'
    ];

    return '${date.day} ${months[date.month - 1]} ${date.year}';
  }

  String _formatTime(dynamic value) {
    final date = _parseDate(value);

    if (date == null) return 'Time unavailable';

    final hour = date.hour % 12 == 0 ? 12 : date.hour % 12;
    final minute = date.minute.toString().padLeft(2, '0');
    final period = date.hour >= 12 ? 'PM' : 'AM';

    return '$hour:$minute $period';
  }

  int get entryCount =>
      records.where((record) => _eventType(record) == 'ENTRY').length;

  int get exitCount =>
      records.where((record) => _eventType(record) == 'EXIT').length;

  Widget _summaryCard(String title, int count, IconData icon) {
    return Expanded(
      child: InfoCard(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Icon(icon, color: smGreen, size: 23),
            const SizedBox(height: 10),
            Text(
              count.toString(),
              style: const TextStyle(
                fontSize: 24,
                fontWeight: FontWeight.bold,
              ),
            ),
            Text(title, style: const TextStyle(color: smMuted)),
          ],
        ),
      ),
    );
  }

  Widget _recordCard(Map<String, dynamic> record) {
    final type = _eventType(record);
    final isEntry = type == 'ENTRY';

    final guardName = record['guard_name']?.toString() ?? 'Unknown guard';

    final occurredAt = record['occurred_at'];

    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: InfoCard(
        child: Row(
          children: [
            Container(
              width: 44,
              height: 44,
              decoration: BoxDecoration(
                color:
                    isEntry ? const Color(0xFFE4F3EA) : const Color(0xFFFFEEE5),
                borderRadius: BorderRadius.circular(12),
              ),
              child: Icon(
                isEntry ? Icons.login : Icons.logout,
                color:
                    isEntry ? const Color(0xFF238653) : const Color(0xFFD97735),
              ),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    isEntry ? 'Entry recorded' : 'Exit recorded',
                    style: const TextStyle(
                      fontWeight: FontWeight.bold,
                      fontSize: 15,
                    ),
                  ),
                  const SizedBox(height: 5),
                  Text(
                    '${_formatDate(occurredAt)} · ${_formatTime(occurredAt)}',
                    style: const TextStyle(color: smMuted),
                  ),
                  const SizedBox(height: 4),
                  Text(
                    'Recorded by: $guardName',
                    style: const TextStyle(
                      color: smMuted,
                      fontSize: 12,
                    ),
                  ),
                ],
              ),
            ),
            Icon(
              Icons.verified_outlined,
              color: smGreen,
              size: 20,
            ),
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return RefreshIndicator(
      onRefresh: _loadHistory,
      child: ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.all(18),
        children: [
          const Text(
            'Your entry and exit records are shown here.',
            style: TextStyle(color: smMuted),
          ),
          const SizedBox(height: 16),
          Row(
            children: [
              _summaryCard(
                'Total entries',
                entryCount,
                Icons.login,
              ),
              const SizedBox(width: 10),
              _summaryCard(
                'Total exits',
                exitCount,
                Icons.logout,
              ),
            ],
          ),
          const SizedBox(height: 22),
          const Text(
            'Movement records',
            style: TextStyle(
              fontSize: 18,
              fontWeight: FontWeight.bold,
            ),
          ),
          const SizedBox(height: 12),
          if (loading)
            const Padding(
              padding: EdgeInsets.all(35),
              child: Center(child: CircularProgressIndicator()),
            )
          else if (errorMessage != null)
            InfoCard(
              child: Column(
                children: [
                  const Icon(Icons.error_outline, color: Colors.red),
                  const SizedBox(height: 8),
                  const Text('Could not load movement history'),
                  const SizedBox(height: 5),
                  Text(
                    errorMessage!,
                    style: const TextStyle(color: smMuted),
                    textAlign: TextAlign.center,
                  ),
                  TextButton(
                    onPressed: _loadHistory,
                    child: const Text('Try again'),
                  ),
                ],
              ),
            )
          else if (records.isEmpty)
            const InfoCard(
              child: Column(
                children: [
                  Icon(
                    Icons.directions_walk,
                    size: 35,
                    color: smMuted,
                  ),
                  SizedBox(height: 10),
                  Text(
                    'No movement records yet',
                    style: TextStyle(
                      fontWeight: FontWeight.bold,
                      fontSize: 16,
                    ),
                  ),
                  SizedBox(height: 5),
                  Text(
                    'Your entry and exit records will appear here when the security guard records them.',
                    textAlign: TextAlign.center,
                    style: TextStyle(color: smMuted),
                  ),
                ],
              ),
            )
          else
            ...records.map(_recordCard),
        ],
      ),
    );
  }
}

class NotificationsPage extends StatefulWidget {
  const NotificationsPage({super.key});

  @override
  State<NotificationsPage> createState() => _NotificationsPageState();
}

class _NotificationsPageState extends State<NotificationsPage> {
  bool loading = true;

  String? errorMessage;

  bool clearing = false;

  List<Map<String, dynamic>> notifications = [];

  final Set<int> markingIds = {};

  @override
  void initState() {
    super.initState();
    _loadNotifications();
  }

  Future<void> _loadNotifications({
    bool showLoading = true,
  }) async {
    if (showLoading) {
      setState(() {
        loading = true;
      });
    }

    try {
      final response = await smartMessApi.get('/notifications');

      final data = response['notifications'] as List? ?? [];

      if (!mounted) return;

      setState(() {
        notifications =
            data.map((item) => Map<String, dynamic>.from(item as Map)).toList();

        loading = false;
        errorMessage = null;
      });
    } catch (error) {
      if (!mounted) return;

      setState(() {
        loading = false;
        errorMessage = error.toString();
      });
    }
  }

  bool _isRead(Map<String, dynamic> notification) {
    final readAt = notification['read_at'];

    return readAt != null && readAt.toString().isNotEmpty;
  }

  int get unreadCount {
    return notifications.where((notification) => !_isRead(notification)).length;
  }

  String _timeAgo(dynamic value) {
    if (value == null) return 'Date unavailable';

    final raw = value.toString().replaceFirst(' ', 'T');

    final date = DateTime.tryParse(raw);

    if (date == null) return value.toString();

    final difference = DateTime.now().difference(date);

    if (difference.isNegative) {
      return '${date.day}/${date.month}/${date.year}';
    }

    if (difference.inMinutes < 1) {
      return 'Just now';
    }

    if (difference.inHours < 1) {
      return '${difference.inMinutes}m ago';
    }

    if (difference.inDays < 1) {
      return '${difference.inHours}h ago';
    }

    if (difference.inDays < 7) {
      return '${difference.inDays}d ago';
    }

    return '${date.day}/${date.month}/${date.year}';
  }

  IconData _notificationIcon(String title) {
    final value = title.toLowerCase();

    if (value.contains('cleaning') || value.contains('duty')) {
      return Icons.cleaning_services_outlined;
    }

    if (value.contains('payment') ||
        value.contains('rent') ||
        value.contains('bill')) {
      return Icons.payments_outlined;
    }

    if (value.contains('menu') || value.contains('meal')) {
      return Icons.restaurant_menu;
    }

    if (value.contains('reply') || value.contains('report')) {
      return Icons.reply_outlined;
    }

    return Icons.notifications_active_outlined;
  }

  Future<void> _markAsRead(
    Map<String, dynamic> notification,
  ) async {
    final id = int.tryParse(
          notification['id']?.toString() ?? '',
        ) ??
        0;

    if (id <= 0 || _isRead(notification)) {
      return;
    }

    setState(() {
      markingIds.add(id);
    });

    try {
      await smartMessApi.post(
        '/notifications/$id/read',
        {},
      );

      if (!mounted) return;

      setState(() {
        notification['read_at'] = DateTime.now().toIso8601String();
      });

      _snack(context, 'Notification marked as read.');
    } catch (error) {
      if (!mounted) return;

      _snack(
        context,
        'Could not update notification: $error',
      );
    } finally {
      if (mounted) {
        setState(() {
          markingIds.remove(id);
        });
      }
    }
  }

  Widget _notificationCard(
    Map<String, dynamic> notification,
  ) {
    final title = notification['title']?.toString() ?? 'Notification';

    final body = notification['body']?.toString() ?? '';

    final isRead = _isRead(notification);

    final id = int.tryParse(
          notification['id']?.toString() ?? '',
        ) ??
        0;

    final isMarking = markingIds.contains(id);

    return Padding(
      padding: const EdgeInsets.only(bottom: 12),
      child: InfoCard(
        color: isRead ? null : const Color(0xFFF0F8F3),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Container(
                  width: 43,
                  height: 43,
                  decoration: BoxDecoration(
                    color: isRead
                        ? const Color(0xFFE9EFEB)
                        : const Color(0xFFDDF2E8),
                    borderRadius: BorderRadius.circular(12),
                  ),
                  child: Icon(
                    _notificationIcon(title),
                    color: smGreen,
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        title,
                        style: const TextStyle(
                          fontWeight: FontWeight.bold,
                          fontSize: 15,
                        ),
                      ),
                      const SizedBox(height: 5),
                      Text(
                        body,
                        style: const TextStyle(
                          color: smMuted,
                        ),
                      ),
                      const SizedBox(height: 7),
                      Text(
                        _timeAgo(
                          notification['created_at'],
                        ),
                        style: const TextStyle(
                          color: smMuted,
                          fontSize: 12,
                        ),
                      ),
                    ],
                  ),
                ),
                const SizedBox(width: 8),
                Icon(
                  isRead
                      ? Icons.check_circle_outline
                      : Icons.mark_email_unread_outlined,
                  size: 20,
                  color: isRead ? smMuted : smGreen,
                ),
              ],
            ),
            const SizedBox(height: 10),
            Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                StatusPill(
                  isRead ? 'Read' : 'Unread',
                  color: isRead
                      ? const Color(0xFFE8F0ED)
                      : const Color(0xFFDDF2E8),
                ),
                if (!isRead)
                  TextButton.icon(
                    onPressed:
                        isMarking ? null : () => _markAsRead(notification),
                    icon: isMarking
                        ? const SizedBox(
                            height: 15,
                            width: 15,
                            child: CircularProgressIndicator(
                              strokeWidth: 2,
                            ),
                          )
                        : const Icon(
                            Icons.done,
                            size: 17,
                          ),
                    label: const Text('Mark as read'),
                  ),
              ],
            ),
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return RefreshIndicator(
      onRefresh: () => _loadNotifications(
        showLoading: false,
      ),
      child: ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.all(18),
        children: [
          const Text(
            'Stay updated with your mess activities.',
            style: TextStyle(color: smMuted),
          ),
          const SizedBox(height: 16),
          InfoCard(
            child: Row(
              children: [
                const Icon(
                  Icons.notifications_active_outlined,
                  color: smGreen,
                  size: 28,
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Text(
                        'Your notifications',
                        style: TextStyle(
                          fontWeight: FontWeight.bold,
                        ),
                      ),
                      const SizedBox(height: 4),
                      Text(
                        '$unreadCount unread notifications',
                        style: const TextStyle(
                          color: smMuted,
                        ),
                      ),
                    ],
                  ),
                ),
                IconButton(
                  onPressed: () => _loadNotifications(),
                  icon: const Icon(Icons.refresh),
                  tooltip: 'Refresh notifications',
                ),
              ],
            ),
          ),
          const SizedBox(height: 20),
          const Text(
            'Recent notifications',
            style: TextStyle(
              fontSize: 18,
              fontWeight: FontWeight.bold,
            ),
          ),
          const SizedBox(height: 12),
          if (loading)
            const Padding(
              padding: EdgeInsets.all(35),
              child: Center(
                child: CircularProgressIndicator(),
              ),
            )
          else if (errorMessage != null)
            InfoCard(
              child: Column(
                children: [
                  const Icon(
                    Icons.error_outline,
                    color: Colors.red,
                    size: 32,
                  ),
                  const SizedBox(height: 8),
                  const Text(
                    'Could not load notifications',
                  ),
                  const SizedBox(height: 6),
                  Text(
                    errorMessage!,
                    textAlign: TextAlign.center,
                    style: const TextStyle(
                      color: smMuted,
                    ),
                  ),
                  TextButton(
                    onPressed: () => _loadNotifications(),
                    child: const Text('Try again'),
                  ),
                ],
              ),
            )
          else if (notifications.isEmpty)
            const InfoCard(
              child: Column(
                children: [
                  Icon(
                    Icons.notifications_none,
                    size: 38,
                    color: smMuted,
                  ),
                  SizedBox(height: 10),
                  Text(
                    'No notifications yet',
                    style: TextStyle(
                      fontWeight: FontWeight.bold,
                      fontSize: 16,
                    ),
                  ),
                  SizedBox(height: 6),
                  Text(
                    'New cleaning assignments and manager replies will appear here.',
                    textAlign: TextAlign.center,
                    style: TextStyle(color: smMuted),
                  ),
                ],
              ),
            )
          else
            ...notifications.map(_notificationCard),
        ],
      ),
    );
  }
}

class ReportProblemPage extends StatefulWidget {
  const ReportProblemPage({super.key});

  @override
  State<ReportProblemPage> createState() => _ReportProblemPageState();
}

class _ReportProblemPageState extends State<ReportProblemPage> {
  String topic = 'Room';

  final message = TextEditingController();

  bool loadingReports = true;
  bool submitting = false;

  String? errorMessage;

  List<Map<String, dynamic>> reports = [];

  @override
  void initState() {
    super.initState();
    _loadReports();
  }

  @override
  void dispose() {
    message.dispose();
    super.dispose();
  }

  Future<void> _loadReports() async {
    setState(() {
      loadingReports = true;
      errorMessage = null;
    });

    try {
      final response = await smartMessApi.get('/issues');

      final data = response['issues'] as List? ?? [];

      if (!mounted) return;

      setState(() {
        reports =
            data.map((item) => Map<String, dynamic>.from(item as Map)).toList();

        loadingReports = false;
      });
    } catch (error) {
      if (!mounted) return;

      setState(() {
        errorMessage = error.toString();
        loadingReports = false;
      });
    }
  }

  Future<void> _submitReport() async {
    final reportMessage = message.text.trim();

    if (reportMessage.isEmpty) {
      _snack(context, 'Please write a message before submitting.');
      return;
    }

    setState(() {
      submitting = true;
    });

    try {
      await smartMessApi.post('/issues', {
        'topic': topic,
        'message': reportMessage,
      });

      if (!mounted) return;

      message.clear();

      _snack(context, 'Your report was sent to the manager.');

      await _loadReports();
    } catch (error) {
      if (!mounted) return;

      _snack(
        context,
        'Could not send your report: ${error.toString()}',
      );
    } finally {
      if (mounted) {
        setState(() {
          submitting = false;
        });
      }
    }
  }

  String _formatDate(dynamic value) {
    if (value == null) return 'Date unavailable';

    final raw = value.toString().replaceFirst(' ', 'T');
    final date = DateTime.tryParse(raw);

    if (date == null) return 'Date unavailable';

    return '${date.day}/${date.month}/${date.year}';
  }

  Widget _reportCard(Map<String, dynamic> report) {
    final reportTopic = report['topic']?.toString() ?? 'Other';
    final reportMessage = report['message']?.toString() ?? '';
    final status = report['status']?.toString() ?? 'Open';

    final managerReply = report['manager_reply']?.toString().trim() ?? '';

    final isReplied = status.toLowerCase() == 'replied';

    return Padding(
      padding: const EdgeInsets.only(bottom: 12),
      child: InfoCard(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    reportTopic,
                    style: const TextStyle(
                      fontSize: 16,
                      fontWeight: FontWeight.bold,
                    ),
                  ),
                ),
                StatusPill(
                  status,
                  color: isReplied
                      ? const Color(0xFFDDF2E8)
                      : const Color(0xFFFFEFCB),
                ),
              ],
            ),
            const SizedBox(height: 6),
            Text(
              'Submitted: ${_formatDate(report['created_at'])}',
              style: const TextStyle(
                color: smMuted,
                fontSize: 12,
              ),
            ),
            const SizedBox(height: 12),
            Text(reportMessage),
            if (managerReply.isNotEmpty) ...[
              const SizedBox(height: 14),
              Container(
                width: double.infinity,
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(
                  color: const Color(0xFFEAF5EF),
                  borderRadius: BorderRadius.circular(10),
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Row(
                      children: [
                        Icon(
                          Icons.reply,
                          size: 18,
                          color: smGreen,
                        ),
                        SizedBox(width: 6),
                        Text(
                          'Manager reply',
                          style: TextStyle(
                            fontWeight: FontWeight.bold,
                            color: smGreen,
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 7),
                    Text(managerReply),
                  ],
                ),
              ),
            ],
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return RefreshIndicator(
      onRefresh: _loadReports,
      child: ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.all(18),
        children: [
          const Text(
            'Your manager will see this. Be as specific as you can.',
            style: TextStyle(color: smMuted),
          ),
          const SizedBox(height: 16),
          const Text(
            'What is it about?',
            style: TextStyle(fontWeight: FontWeight.bold),
          ),
          const SizedBox(height: 8),
          Wrap(
            spacing: 7,
            children: ['Food', 'Room', 'Bills', 'Other'].map((value) {
              return ChoiceChip(
                label: Text(value),
                selected: topic == value,
                selectedColor: const Color(0xFFDDF2E8),
                onSelected: (_) {
                  setState(() {
                    topic = value;
                  });
                },
              );
            }).toList(),
          ),
          const SizedBox(height: 14),
          TextField(
            controller: message,
            maxLines: 5,
            maxLength: 1000,
            decoration: const InputDecoration(
              labelText: 'Describe your problem',
              hintText: 'Write your problem here...',
              alignLabelWithHint: true,
              border: OutlineInputBorder(),
            ),
          ),
          const SizedBox(height: 10),
          SizedBox(
            width: double.infinity,
            child: FilledButton.icon(
              onPressed: submitting ? null : _submitReport,
              icon: submitting
                  ? const SizedBox(
                      width: 18,
                      height: 18,
                      child: CircularProgressIndicator(
                        strokeWidth: 2,
                      ),
                    )
                  : const Icon(Icons.send),
              label: Text(
                submitting ? 'Sending...' : 'Send to manager',
              ),
            ),
          ),
          const SizedBox(height: 25),
          const Text(
            'My recent reports',
            style: TextStyle(
              fontWeight: FontWeight.bold,
              fontSize: 18,
            ),
          ),
          const SizedBox(height: 12),
          if (loadingReports)
            const Padding(
              padding: EdgeInsets.all(25),
              child: Center(
                child: CircularProgressIndicator(),
              ),
            )
          else if (errorMessage != null)
            InfoCard(
              child: Column(
                children: [
                  const Icon(
                    Icons.error_outline,
                    color: Colors.red,
                    size: 30,
                  ),
                  const SizedBox(height: 8),
                  const Text('Could not load your reports'),
                  const SizedBox(height: 8),
                  Text(
                    errorMessage!,
                    textAlign: TextAlign.center,
                    style: const TextStyle(color: smMuted),
                  ),
                  TextButton(
                    onPressed: _loadReports,
                    child: const Text('Try again'),
                  ),
                ],
              ),
            )
          else if (reports.isEmpty)
            const InfoCard(
              child: Column(
                children: [
                  Icon(
                    Icons.inbox_outlined,
                    size: 35,
                    color: smMuted,
                  ),
                  SizedBox(height: 10),
                  Text(
                    'No reports yet',
                    style: TextStyle(
                      fontWeight: FontWeight.bold,
                      fontSize: 16,
                    ),
                  ),
                  SizedBox(height: 5),
                  Text(
                    'Your submitted reports will appear here.',
                    textAlign: TextAlign.center,
                    style: TextStyle(color: smMuted),
                  ),
                ],
              ),
            )
          else
            ...reports.map(_reportCard),
        ],
      ),
    );
  }
}

class InfoCard extends StatelessWidget {
  final Widget child;
  final Color? color;
  const InfoCard({super.key, required this.child, this.color});
  @override
  Widget build(BuildContext context) => Card(
      color: color,
      child: Padding(padding: const EdgeInsets.all(16), child: child));
}

class MetricCard extends StatelessWidget {
  final String label, value;
  const MetricCard({super.key, required this.label, required this.value});
  @override
  Widget build(BuildContext context) => InfoCard(
          child:
              Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text(label, style: const TextStyle(color: smMuted, fontSize: 12)),
        const SizedBox(height: 4),
        Text(value,
            style: const TextStyle(fontSize: 17, fontWeight: FontWeight.bold))
      ]));
}

class StatusPill extends StatelessWidget {
  final String text;
  final Color color;
  const StatusPill(this.text, {super.key, required this.color});
  @override
  Widget build(BuildContext context) => Container(
      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
      decoration:
          BoxDecoration(color: color, borderRadius: BorderRadius.circular(20)),
      child: Text(text,
          style: const TextStyle(
              fontSize: 12, fontWeight: FontWeight.w700, color: smInk)));
}

class MenuLine extends StatelessWidget {
  final String left, right;
  const MenuLine(this.left, this.right, {super.key});
  @override
  Widget build(BuildContext context) => Padding(
      padding: const EdgeInsets.symmetric(vertical: 7),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Expanded(
            child: Text(left,
                style: const TextStyle(fontWeight: FontWeight.w700))),
        const SizedBox(width: 8),
        Flexible(
            child: Text(right,
                textAlign: TextAlign.right,
                style: const TextStyle(color: smMuted)))
      ]));
}

class StepLine extends StatelessWidget {
  final String n, text;
  const StepLine(this.n, this.text, {super.key});
  @override
  Widget build(BuildContext context) => Padding(
      padding: const EdgeInsets.only(top: 10),
      child: Row(children: [
        CircleAvatar(
            radius: 13,
            backgroundColor: const Color(0xFFDDF2E8),
            child: Text(n,
                style: const TextStyle(
                    color: smGreen, fontWeight: FontWeight.bold))),
        const SizedBox(width: 10),
        Expanded(child: Text(text))
      ]));
}

void _snack(BuildContext context, String text) =>
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(text)));
void _open(BuildContext context, String page) =>
    Navigator.of(context).push(MaterialPageRoute(
        builder: (_) => _SimplePage(
            title: page,
            child: page == 'Join a mess'
                ? const JoinMessPage()
                : page == 'Edit profile'
                    ? const EditProfilePage()
                    : page == 'Report a problem'
                        ? const ReportProblemPage()
                        : const MealPlanPage())));

class _SimplePage extends StatelessWidget {
  final String title;
  final Widget child;
  const _SimplePage({required this.title, required this.child});
  @override
  Widget build(BuildContext context) =>
      Scaffold(appBar: AppBar(title: Text(title)), body: child);
}

String _weekday(int d) =>
    ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'][d];
String _month(int m) => [
      '',
      'Jan',
      'Feb',
      'Mar',
      'Apr',
      'May',
      'Jun',
      'Jul',
      'Aug',
      'Sep',
      'Oct',
      'Nov',
      'Dec'
    ][m];



class _MapLocationSelection {
  const _MapLocationSelection({
    required this.position,
    this.address,
  });

  final LatLng position;
  final String? address;
}

class _NearbyMessMapPickerDialog extends StatefulWidget {
  const _NearbyMessMapPickerDialog({
    required this.initialPosition,
    required this.messes,
    required this.tileUrlTemplate,
    required this.geocodingBaseUrl,
    required this.onJoinMess,
  });

  final LatLng initialPosition;
  final List<Map<String, dynamic>> messes;
  final String tileUrlTemplate;
  final String geocodingBaseUrl;
  final Future<String?> Function(Map<String, dynamic> mess) onJoinMess;

  @override
  State<_NearbyMessMapPickerDialog> createState() =>
      _NearbyMessMapPickerDialogState();
}

class _NearbyMessMapPickerDialogState
    extends State<_NearbyMessMapPickerDialog> {
  late LatLng _selectedPosition;
  late final OpenStreetMapPlaceSearch _placeSearch;
  final MapController _mapController = MapController();
  final TextEditingController _placeSearchController = TextEditingController();

  List<OsmPlaceSearchResult> _searchResults = [];
  Map<String, dynamic>? _selectedMess;
  String? _selectedAddress;
  String? _searchError;
  String? _selectedMessJoinError;
  bool _searching = false;
  bool _joiningSelectedMess = false;
  bool _selectedMessJoinSent = false;
  String? _joinRequestSentMessCode;

  @override
  void initState() {
    super.initState();
    _selectedPosition = widget.initialPosition;
    _placeSearch = OpenStreetMapPlaceSearch(baseUrl: widget.geocodingBaseUrl);
  }

  @override
  void dispose() {
    _placeSearchController.dispose();
    _mapController.dispose();
    super.dispose();
  }

  void _updateSelectedPosition(LatLng position) {
    setState(() {
      _selectedPosition = position;
      _selectedAddress = null;
    });
  }

  void _handleMapPositionChanged(MapCamera camera, bool hasGesture) {
    if (!hasGesture || camera.center == _selectedPosition) return;

    setState(() {
      _selectedPosition = camera.center;
      _selectedAddress = null;
    });
  }

  Future<void> _searchPlaces() async {
    final query = _placeSearchController.text.trim();
    if (query.length < 2) {
      setState(() {
        _searchError = 'Enter at least two characters to search.';
        _searchResults = [];
      });
      return;
    }

    setState(() {
      _searching = true;
      _searchError = null;
      _searchResults = [];
    });

    try {
      // Search runs only after the user submits the form. Nominatim does not
      // permit client-side autocomplete and limits public API usage to 1 req/s.
      final results = await _placeSearch.search(query);
      if (!mounted) return;

      setState(() {
        _searchResults = results;
        _searchError = results.isEmpty
            ? 'No matching place found. Try another search or move the map.'
            : null;
      });
    } catch (error) {
      if (!mounted) return;
      setState(() {
        _searchError = error is OsmPlaceSearchException
            ? error.message
            : 'Place search failed. Check your connection and try again.';
      });
    } finally {
      if (mounted) setState(() => _searching = false);
    }
  }

  void _selectPlace(OsmPlaceSearchResult place) {
    setState(() {
      _selectedPosition = place.position;
      _selectedAddress = place.displayName;
      _placeSearchController.text = place.displayName;
      _searchResults = [];
      _searchError = null;
    });
    _mapController.move(place.position, 16);
  }

  void _showMessMarkerDetails(Map<String, dynamic> mess) {
    setState(() {
      _selectedMess = mess;
      _selectedMessJoinError = null;
      _selectedMessJoinSent =
          _joinRequestSentMessCode == mess['mess_code']?.toString();
    });
  }

  Future<void> _joinSelectedMess() async {
    final selectedMess = _selectedMess;
    if (selectedMess == null ||
        _joiningSelectedMess ||
        _selectedMessJoinSent) {
      return;
    }

    setState(() {
      _joiningSelectedMess = true;
      _selectedMessJoinError = null;
    });

    final requestedMessCode = selectedMess['mess_code']?.toString();
    final error = await widget.onJoinMess(selectedMess);
    if (!mounted) return;

    setState(() {
      _joiningSelectedMess = false;
      if (error == null && requestedMessCode != null) {
        _joinRequestSentMessCode = requestedMessCode;
      }
      if (_selectedMess?['mess_code']?.toString() == requestedMessCode) {
        _selectedMessJoinSent = error == null;
        _selectedMessJoinError = error;
      }
    });
  }

  Widget _messMapDetailChip(String label, String value) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 6),
      decoration: BoxDecoration(
        color: const Color(0xFFF1F6F3),
        borderRadius: BorderRadius.circular(8),
      ),
      child: Text(
        '$label: $value',
        style: const TextStyle(
          color: smInk,
          fontSize: 11,
          fontWeight: FontWeight.w600,
        ),
      ),
    );
  }

  Widget _selectedMessDetailsCard() {
    final selectedMess = _selectedMess;
    if (selectedMess == null) return const SizedBox.shrink();

    final name = selectedMess['name']?.toString().trim().isNotEmpty == true
        ? selectedMess['name'].toString()
        : 'Unnamed mess';
    final code = selectedMess['mess_code']?.toString() ?? 'Not provided';
    final address = selectedMess['address']?.toString().trim() ?? '';
    final members =
        int.tryParse(selectedMess['active_members']?.toString() ?? '') ?? 0;
    final capacity =
        int.tryParse(selectedMess['capacity']?.toString() ?? '') ?? 0;
    final spots = (capacity - members).clamp(0, capacity);
    final distance = double.tryParse(
      selectedMess['distance_km']?.toString() ?? '',
    );
    final distanceLabel = distance == null
        ? null
        : distance < 1
            ? '${(distance * 1000).round()} m'
            : '${distance.toStringAsFixed(1)} km';

    return Positioned(
      left: 10,
      right: 10,
      bottom: 10,
      child: Material(
        color: Colors.white,
        elevation: 10,
        borderRadius: BorderRadius.circular(16),
        clipBehavior: Clip.antiAlias,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(14, 12, 14, 12),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  const CircleAvatar(
                    radius: 19,
                    backgroundColor: Color(0xFFDDF2E8),
                    child: Icon(
                      Icons.home_work_outlined,
                      color: smGreen,
                      size: 20,
                    ),
                  ),
                  const SizedBox(width: 10),
                  Expanded(
                    child: Text(
                      name,
                      maxLines: 2,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(
                        color: smInk,
                        fontSize: 15,
                        fontWeight: FontWeight.bold,
                      ),
                    ),
                  ),
                  IconButton(
                    visualDensity: VisualDensity.compact,
                    tooltip: 'Close mess details',
                    onPressed: () {
                      setState(() {
                        _selectedMess = null;
                        _selectedMessJoinError = null;
                      });
                    },
                    icon: const Icon(Icons.close, size: 19),
                  ),
                ],
              ),
              const SizedBox(height: 7),
              Wrap(
                spacing: 7,
                runSpacing: 6,
                children: [
                  _messMapDetailChip('Mess ID', code),
                  _messMapDetailChip('Members', '$members / $capacity'),
                  if (distanceLabel != null)
                    _messMapDetailChip('Distance', distanceLabel),
                  _messMapDetailChip('Spots', '$spots available'),
                ],
              ),
              if (address.isNotEmpty) ...[
                const SizedBox(height: 8),
                Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Icon(
                      Icons.location_on_outlined,
                      size: 16,
                      color: smMuted,
                    ),
                    const SizedBox(width: 5),
                    Expanded(
                      child: Text(
                        address,
                        maxLines: 2,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(
                          color: smMuted,
                          fontSize: 12,
                        ),
                      ),
                    ),
                  ],
                ),
              ],
              if (_selectedMessJoinError != null) ...[
                const SizedBox(height: 8),
                Text(
                  'Could not send request: $_selectedMessJoinError',
                  style: const TextStyle(color: Colors.red, fontSize: 12),
                ),
              ],
              const SizedBox(height: 10),
              if (_selectedMessJoinSent)
                Container(
                  width: double.infinity,
                  padding: const EdgeInsets.all(10),
                  decoration: BoxDecoration(
                    color: const Color(0xFFDDF2E8),
                    borderRadius: BorderRadius.circular(9),
                  ),
                  child: const Row(
                    children: [
                      Icon(Icons.check_circle, color: smGreen, size: 18),
                      SizedBox(width: 8),
                      Expanded(
                        child: Text(
                          'Join request sent. Waiting for manager approval.',
                          style: TextStyle(
                            color: smGreen,
                            fontSize: 12,
                            fontWeight: FontWeight.w600,
                          ),
                        ),
                      ),
                    ],
                  ),
                )
              else
                SizedBox(
                  width: double.infinity,
                  child: FilledButton.icon(
                    onPressed: _joiningSelectedMess || spots == 0
                        ? null
                        : _joinSelectedMess,
                    icon: _joiningSelectedMess
                        ? const SizedBox(
                            width: 16,
                            height: 16,
                            child: CircularProgressIndicator(
                              strokeWidth: 2,
                              color: Colors.white,
                            ),
                          )
                        : const Icon(Icons.login, size: 18),
                    label: Text(
                      _joiningSelectedMess
                          ? 'Sending request...'
                          : spots == 0
                              ? 'No available spots'
                              : 'Request to join this mess',
                    ),
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }

  List<Marker> _buildMarkers() {
    final markers = <Marker>[
      Marker(
        point: _selectedPosition,
        width: 46,
        height: 46,
        alignment: Alignment.bottomCenter,
        child: const Icon(
          Icons.location_pin,
          color: Colors.blue,
          size: 44,
        ),
      ),
    ];

    for (final mess in widget.messes) {
      final latitude = double.tryParse(mess['latitude']?.toString() ?? '');
      final longitude = double.tryParse(mess['longitude']?.toString() ?? '');
      if (latitude == null ||
          longitude == null ||
          !latitude.isFinite ||
          !longitude.isFinite ||
          latitude < -90 ||
          latitude > 90 ||
          longitude < -180 ||
          longitude > 180) {
        continue;
      }

      final messName = mess['name']?.toString().trim().isNotEmpty == true
          ? mess['name'].toString().trim()
          : 'Unnamed mess';
      final isSelected =
          _selectedMess?['mess_code']?.toString() ==
          mess['mess_code']?.toString();

      markers.add(
        Marker(
          point: LatLng(latitude, longitude),
          // Keep marker bounds square. Non-square marker dimensions can cause
          // visual drift from the geographic point while zooming.
          width: 174,
          height: 174,
          alignment: Alignment.center,
          child: SizedBox.expand(
            child: Stack(
              alignment: Alignment.center,
              children: [
                Positioned(
                  top: 20,
                  left: 0,
                  right: 0,
                  child: Center(
                    child: GestureDetector(
                      behavior: HitTestBehavior.opaque,
                      onTap: () => _showMessMarkerDetails(mess),
                      child: Container(
                        constraints: const BoxConstraints(maxWidth: 164),
                        padding: const EdgeInsets.symmetric(
                          horizontal: 9,
                          vertical: 5,
                        ),
                        decoration: BoxDecoration(
                          color: isSelected ? smGreen : Colors.white,
                          borderRadius: BorderRadius.circular(7),
                          border: Border.all(
                            color: isSelected
                                ? smGreen
                                : const Color(0xFFD5DFDA),
                          ),
                          boxShadow: [
                            BoxShadow(
                              color: Colors.black.withValues(alpha: 0.16),
                              blurRadius: 4,
                              offset: const Offset(0, 2),
                            ),
                          ],
                        ),
                        child: Text(
                          messName,
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          textAlign: TextAlign.center,
                          style: TextStyle(
                            color: isSelected ? Colors.white : smInk,
                            fontSize: 11,
                            fontWeight: FontWeight.w700,
                          ),
                        ),
                      ),
                    ),
                  ),
                ),
                Material(
                  color: Colors.white,
                  elevation: 3,
                  shape: const CircleBorder(),
                  child: InkWell(
                    customBorder: const CircleBorder(),
                    onTap: () => _showMessMarkerDetails(mess),
                    child: const SizedBox(
                      width: 42,
                      height: 42,
                      child: Icon(
                        Icons.home_work_rounded,
                        color: smGreen,
                        size: 22,
                      ),
                    ),
                  ),
                ),
              ],
            ),
          ),
        ),
      );
    }

    return markers;
  }

  @override
  Widget build(BuildContext context) {
    final screenHeight = MediaQuery.of(context).size.height;

    return Dialog(
      insetPadding: const EdgeInsets.all(12),
      child: SizedBox(
        width: 620,
        height: screenHeight * 0.88,
        child: Column(
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 14, 8, 8),
              child: Row(
                children: [
                  const Expanded(
                    child: Text(
                      'Choose a search location',
                      style: TextStyle(
                        color: smInk,
                        fontSize: 18,
                        fontWeight: FontWeight.bold,
                      ),
                    ),
                  ),
                  IconButton(
                    tooltip: 'Close',
                    onPressed: () => Navigator.pop(context),
                    icon: const Icon(Icons.close),
                  ),
                ],
              ),
            ),
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: 14),
              child: Row(
                children: [
                  Expanded(
                    child: TextField(
                      controller: _placeSearchController,
                      textInputAction: TextInputAction.search,
                      onSubmitted: (_) => _searchPlaces(),
                      decoration: const InputDecoration(
                        hintText: 'Search a place, area or address in Bangladesh',
                        prefixIcon: Icon(Icons.search),
                        border: OutlineInputBorder(),
                        isDense: true,
                      ),
                    ),
                  ),
                  const SizedBox(width: 8),
                  IconButton.filled(
                    tooltip: 'Search place',
                    onPressed: _searching ? null : _searchPlaces,
                    icon: _searching
                        ? const SizedBox(
                            width: 18,
                            height: 18,
                            child: CircularProgressIndicator(strokeWidth: 2),
                          )
                        : const Icon(Icons.search),
                  ),
                ],
              ),
            ),
            if (_searching) const LinearProgressIndicator(minHeight: 2),
            if (_searchError != null)
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 6, 16, 4),
                child: Align(
                  alignment: Alignment.centerLeft,
                  child: Text(
                    _searchError!,
                    style: const TextStyle(color: Colors.red, fontSize: 12),
                  ),
                ),
              ),
            if (_searchResults.isNotEmpty)
              ConstrainedBox(
                constraints: const BoxConstraints(maxHeight: 160),
                child: ListView.separated(
                  shrinkWrap: true,
                  padding: const EdgeInsets.symmetric(
                    horizontal: 14,
                    vertical: 6,
                  ),
                  itemCount: _searchResults.length,
                  separatorBuilder: (_, __) => const Divider(height: 1),
                  itemBuilder: (context, index) {
                    final place = _searchResults[index];
                    return ListTile(
                      dense: true,
                      leading: const Icon(Icons.place_outlined),
                      title: Text(place.primaryName),
                      subtitle: place.secondaryName.isEmpty
                          ? null
                          : Text(place.secondaryName),
                      onTap: () => _selectPlace(place),
                    );
                  },
                ),
              ),
            Expanded(
              child: Stack(
                children: [
                  FlutterMap(
                    mapController: _mapController,
                    options: MapOptions(
                      initialCenter: _selectedPosition,
                      initialZoom: 14,
                      minZoom: 4,
                      maxZoom: 19,
                      onTap: (_, position) =>
                          _updateSelectedPosition(position),
                      onPositionChanged: _handleMapPositionChanged,
                    ),
                    children: [
                      TileLayer(
                        urlTemplate: widget.tileUrlTemplate,
                        userAgentPackageName: 'com.example.mobile_app',
                        tileProvider: NetworkTileProvider(
                          headers: {
                            'User-Agent':
                                'SmartMessAI/1.2 (+https://smartmess-ai-public.vercel.app; contact: smartmessai@gmail.com)',
                          },
                        ),
                        maxZoom: 19,
                      ),
                      MarkerLayer(markers: _buildMarkers()),
                      SimpleAttributionLayer.singleLink(
                        text: '© OpenStreetMap contributors',
                        foregroundColor: smInk,
                        backgroundColor: Colors.white,
                      ),
                    ],
                  ),
                  if (_selectedMess != null) _selectedMessDetailsCard(),
                  Positioned(
                    top: 10,
                    left: 10,
                    right: 10,
                    child: IgnorePointer(
                      child: DecoratedBox(
                        decoration: BoxDecoration(
                          color: Colors.white.withValues(alpha: 0.94),
                          borderRadius: BorderRadius.circular(8),
                        ),
                        child: const Padding(
                          padding: EdgeInsets.all(8),
                          child: Text(
                            'Tap the map or move it to choose the search centre. Mess markers show their names; tap one for details.',
                            style: TextStyle(fontSize: 11, color: smInk),
                            textAlign: TextAlign.center,
                          ),
                        ),
                      ),
                    ),
                  ),
                ],
              ),
            ),
            Padding(
              padding: const EdgeInsets.fromLTRB(14, 10, 14, 12),
              child: Row(
                children: [
                  Expanded(
                    child: Text(
                      _selectedAddress ??
                          '${_selectedPosition.latitude.toStringAsFixed(5)}, ${_selectedPosition.longitude.toStringAsFixed(5)}',
                      maxLines: 2,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(
                        fontSize: 12,
                        color: smMuted,
                      ),
                    ),
                  ),
                  const SizedBox(width: 8),
                  FilledButton(
                    onPressed: () => Navigator.pop(
                      context,
                      _MapLocationSelection(
                        position: _selectedPosition,
                        address: _selectedAddress,
                      ),
                    ),
                    child: const Text('Search here'),
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}
