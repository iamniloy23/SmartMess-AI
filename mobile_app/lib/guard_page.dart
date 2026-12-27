import 'package:flutter/material.dart';
import 'api_client.dart';

class GuardPage extends StatefulWidget {
  final Future<void> Function(BuildContext context) onLogout;

  const GuardPage({
    super.key,
    required this.onLogout,
  });

  @override
  State<GuardPage> createState() => _GuardPageState();
}

class _GuardPageState extends State<GuardPage> {
  List<Map<String, dynamic>> members = [];
  List<Map<String, dynamic>> records = [];
  List<Map<String, dynamic>> assignedMesses = [];

  String? selectedMembershipId;
  String? selectedMessId;
  String searchQuery = '';

  String guardName = 'Security Guard';
  String guardCode = '';

  bool loading = true;
  bool submitting = false;

  String? errorMessage;

  @override
  void initState() {
    super.initState();
    _loadData();
  }

  // Load the guard profile, active students and gate records.
  Future<void> _loadData({
    bool showLoader = true,
    String? messId,
  }) async {
    if (showLoader) {
      setState(() {
        loading = true;
        errorMessage = null;
      });
    }

    try {
      final profileResult = await smartMessApi.get('/me');
      final messResult = await smartMessApi.get('/guard/messes');
      final user = Map<String, dynamic>.from(profileResult['user'] as Map);
      final loadedMesses = (messResult['messes'] as List? ?? [])
          .map((item) => Map<String, dynamic>.from(item as Map))
          .toList();

      final requestedMessId = (messId ?? selectedMessId)?.trim();
      String? resolvedMessId;
      if (requestedMessId != null && requestedMessId.isNotEmpty) {
        for (final mess in loadedMesses) {
          if (mess['mess_id']?.toString() == requestedMessId) {
            resolvedMessId = requestedMessId;
            break;
          }
        }
      }
      if (resolvedMessId == null && loadedMesses.isNotEmpty) {
        resolvedMessId = loadedMesses.first['mess_id'].toString();
      }

      if (resolvedMessId == null) {
        if (!mounted) return;
        setState(() {
          guardName = user['full_name']?.toString() ?? 'Security Guard';
          guardCode = user['login_id']?.toString() ?? '';
          assignedMesses = loadedMesses;
          selectedMessId = null;
          members = [];
          records = [];
          selectedMembershipId = null;
          loading = false;
          errorMessage =
              'This guard account is not assigned to any mess. Ask the manager to assign it.';
        });
        return;
      }

      final results = await Future.wait([
        smartMessApi.get('/guard/members?mess_id=$resolvedMessId'),
        smartMessApi.get('/gate-events?mess_id=$resolvedMessId'),
      ]);
      final loadedMembers = (results[0]['members'] as List? ?? [])
          .map((item) => Map<String, dynamic>.from(item as Map))
          .toList();
      final loadedRecords = (results[1]['records'] as List? ?? [])
          .map((item) => Map<String, dynamic>.from(item as Map))
          .toList();

      if (!mounted) return;

      setState(() {
        guardName = user['full_name']?.toString() ?? 'Security Guard';
        guardCode = user['login_id']?.toString() ?? '';
        assignedMesses = loadedMesses;
        selectedMessId = resolvedMessId;
        members = loadedMembers;
        records = loadedRecords;

        if (!members.any(
          (member) =>
              member['membership_id'].toString() == selectedMembershipId,
        )) {
          selectedMembershipId = members.isEmpty
              ? null
              : members.first['membership_id'].toString();
        }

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

  List<Map<String, dynamic>> get filteredMembers {
    final query = searchQuery.trim().toLowerCase();

    if (query.isEmpty) return members;

    return members.where((member) {
      final name = member['full_name']?.toString().toLowerCase() ?? '';
      final loginId = member['login_id']?.toString().toLowerCase() ?? '';
      final room = member['room_label']?.toString().toLowerCase() ?? '';

      return name.contains(query) ||
          loginId.contains(query) ||
          room.contains(query);
    }).toList();
  }

  Map<String, dynamic>? get selectedMember {
    for (final member in members) {
      if (member['membership_id'].toString() == selectedMembershipId) {
        return member;
      }
    }

    return null;
  }

  // Find the latest entry/exit event for one student.
  Map<String, dynamic>? _latestEventFor(int membershipId) {
    for (final record in records) {
      if (int.tryParse(record['membership_id'].toString()) == membershipId) {
        return record;
      }
    }

    return null;
  }

  // Return the latest event for a student.
  String _studentStatus(int membershipId) {
    final latest = _latestEventFor(membershipId);

    if (latest == null) return 'No recorded status';

    return latest['event_type'] == 'ENTRY'
        ? 'Currently inside'
        : 'Currently outside';
  }

  int get insideCount {
    return members.where((member) {
      final id = int.parse(member['membership_id'].toString());
      return _studentStatus(id) == 'Currently inside';
    }).length;
  }

  int get outsideCount {
    return members.where((member) {
      final id = int.parse(member['membership_id'].toString());
      return _studentStatus(id) == 'Currently outside';
    }).length;
  }

  int get unrecordedCount {
    return members.length - insideCount - outsideCount;
  }

  String _formatTimestamp(dynamic value) {
    final raw = value?.toString().trim() ?? '';
    if (raw.isEmpty) return 'Time unavailable';

    // Gate-event DATETIME values from the API are UTC but have no timezone suffix.
    // Add the UTC marker before converting the instant to the device's local time.
    final normalized = raw.contains('T') ? raw : raw.replaceFirst(' ', 'T');
    final hasOffset = normalized.endsWith('Z') ||
        (normalized.length >= 6 &&
            (normalized[normalized.length - 6] == '+' ||
                normalized[normalized.length - 6] == '-') &&
            normalized[normalized.length - 3] == ':');
    final timestamp = hasOffset ? normalized : normalized + 'Z';
    final parsed = DateTime.tryParse(timestamp);

    if (parsed == null) return 'Time unavailable';

    final date = parsed.toLocal();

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
      'Dec',
    ];

    final hour = date.hour % 12 == 0 ? 12 : date.hour % 12;
    final minute = date.minute.toString().padLeft(2, '0');
    final period = date.hour >= 12 ? 'PM' : 'AM';

    return '${date.day} ${months[date.month - 1]} ${date.year}'
        ' · $hour:$minute $period';
  }

  Future<void> _recordEvent(String eventType) async {
    final member = selectedMember;

    if (member == null) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Please select a student first.')),
      );
      return;
    }

    if (submitting) return;
    if (selectedMessId == null) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Select an assigned mess first.')),
      );
      return;
    }

    final membershipId = int.parse(
      member['membership_id'].toString(),
    );

    final latest = _latestEventFor(membershipId);
    final latestType = latest?['event_type']?.toString();

    // Prevent duplicate consecutive actions in the UI.
    if (latestType == eventType) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            eventType == 'ENTRY'
                ? 'This student is already marked inside.'
                : 'This student is already marked outside.',
          ),
        ),
      );
      return;
    }

    setState(() => submitting = true);

    try {
      final result = await smartMessApi.post('/gate-events', {
        'mess_id': int.parse(selectedMessId!),
        'membership_id': membershipId,
        'event_type': eventType,
      });

      await _loadData(showLoader: false);

      if (!mounted) return;

      final serverTime = _formatTimestamp(result['server_time']);

      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            '${eventType == 'ENTRY' ? 'Entry' : 'Exit'} recorded successfully · $serverTime',
          ),
        ),
      );
    } catch (error) {
      if (!mounted) return;

      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text('Could not record event: $error'),
        ),
      );
    } finally {
      if (mounted) {
        setState(() => submitting = false);
      }
    }
  }

  Widget _messSelectionCard() {
    if (assignedMesses.isEmpty || selectedMessId == null) {
      return const SizedBox.shrink();
    }

    String messLabel(Map<String, dynamic> mess) {
      final name = mess['mess_name']?.toString().trim() ?? '';
      final code = mess['mess_code']?.toString().trim() ?? '';
      if (name.isEmpty) return code.isEmpty ? 'Assigned mess' : code;
      return code.isEmpty ? name : '$name · $code';
    }

    final selected = assignedMesses.firstWhere(
      (mess) => mess['mess_id']?.toString() == selectedMessId,
      orElse: () => assignedMesses.first,
    );

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Text('Assigned mess', style: TextStyle(fontWeight: FontWeight.bold)),
            const SizedBox(height: 8),
            if (assignedMesses.length == 1)
              Text(messLabel(selected))
            else
              DropdownButtonFormField<String>(
                initialValue: selectedMessId,
                isExpanded: true,
                decoration: const InputDecoration(
                  border: OutlineInputBorder(),
                  contentPadding: EdgeInsets.symmetric(horizontal: 12, vertical: 10),
                ),
                items: assignedMesses.map((mess) {
                  final id = mess['mess_id'].toString();
                  return DropdownMenuItem<String>(
                    value: id,
                    child: Text(messLabel(mess), overflow: TextOverflow.ellipsis),
                  );
                }).toList(),
                onChanged: loading || submitting
                    ? null
                    : (value) {
                        if (value != null && value != selectedMessId) {
                          _loadData(messId: value);
                        }
                      },
              ),
          ],
        ),
      ),
    );
  }

  Widget _metricCard(String label, int value, Color color) {
    return Expanded(
      child: Card(
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Column(
            children: [
              Text(
                value.toString(),
                style: TextStyle(
                  fontSize: 25,
                  fontWeight: FontWeight.bold,
                  color: color,
                ),
              ),
              const SizedBox(height: 4),
              Text(
                label,
                textAlign: TextAlign.center,
                style: const TextStyle(fontSize: 12),
              ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _studentStatusCard(Map<String, dynamic> member) {
    final membershipId = int.parse(
      member['membership_id'].toString(),
    );

    final status = _studentStatus(membershipId);

    Color statusColor;

    if (status == 'Currently inside') {
      statusColor = Colors.green;
    } else if (status == 'Currently outside') {
      statusColor = Colors.orange;
    } else {
      statusColor = Colors.grey;
    }

    final selected = membershipId.toString() == selectedMembershipId;

    return Card(
      color: selected ? const Color(0xFFE6F3EC) : null,
      child: ListTile(
        selected: selected,
        onTap: () {
          setState(() {
            selectedMembershipId = membershipId.toString();
          });
        },
        leading: CircleAvatar(
          child: Text(
            (member['full_name']?.toString().isNotEmpty ?? false)
                ? member['full_name'].toString()[0].toUpperCase()
                : '?',
          ),
        ),
        title: Text(
          member['full_name']?.toString() ?? 'Unknown student',
          style: const TextStyle(fontWeight: FontWeight.bold),
        ),
        subtitle: Text(
          '${member['login_id'] ?? ''} · ${member['room_label'] ?? 'No room'}',
        ),
        trailing: Icon(
          Icons.circle,
          size: 12,
          color: statusColor,
        ),
      ),
    );
  }

  Widget _selectedStudentCard(Map<String, dynamic> member) {
    final membershipId = int.parse(
      member['membership_id'].toString(),
    );

    final latest = _latestEventFor(membershipId);
    final status = _studentStatus(membershipId);

    final isInside = latest?['event_type'] == 'ENTRY';
    final isOutside = latest?['event_type'] == 'EXIT';

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Text(
              'Selected student',
              style: TextStyle(
                fontWeight: FontWeight.bold,
                color: Colors.grey,
              ),
            ),
            const SizedBox(height: 12),
            Row(
              children: [
                CircleAvatar(
                  radius: 24,
                  child: Text(
                    member['full_name'].toString()[0].toUpperCase(),
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        member['full_name']?.toString() ?? '',
                        style: const TextStyle(
                          fontWeight: FontWeight.bold,
                          fontSize: 17,
                        ),
                      ),
                      Text(
                        '${member['login_id'] ?? ''} · ${member['room_label'] ?? 'No room'}',
                        style: const TextStyle(color: Colors.grey),
                      ),
                    ],
                  ),
                ),
              ],
            ),
            const SizedBox(height: 14),
            Container(
              padding: const EdgeInsets.symmetric(
                horizontal: 12,
                vertical: 8,
              ),
              decoration: BoxDecoration(
                color: isInside
                    ? Colors.green.withValues(alpha: 0.12)
                    : isOutside
                        ? Colors.orange.withValues(alpha: 0.12)
                        : Colors.grey.withValues(alpha: 0.12),
                borderRadius: BorderRadius.circular(20),
              ),
              child: Text(
                status,
                style: TextStyle(
                  fontWeight: FontWeight.w600,
                  color: isInside
                      ? Colors.green.shade800
                      : isOutside
                          ? Colors.orange.shade800
                          : Colors.grey.shade700,
                ),
              ),
            ),
            if (latest != null) ...[
              const SizedBox(height: 8),
              Text(
                'Last event: ${latest['event_type']} · ${_formatTimestamp(latest['occurred_at'])}',
                style: const TextStyle(
                  color: Colors.grey,
                  fontSize: 12,
                ),
              ),
            ],
            const SizedBox(height: 18),
            Row(
              children: [
                Expanded(
                  child: FilledButton.icon(
                    onPressed: submitting || isInside
                        ? null
                        : () => _recordEvent('ENTRY'),
                    icon: const Icon(Icons.login),
                    label: const Text('Record entry'),
                  ),
                ),
                const SizedBox(width: 10),
                Expanded(
                  child: OutlinedButton.icon(
                    onPressed: submitting || isOutside
                        ? null
                        : () => _recordEvent('EXIT'),
                    icon: const Icon(Icons.logout),
                    label: const Text('Record exit'),
                  ),
                ),
              ],
            ),
            if (submitting) ...[
              const SizedBox(height: 12),
              const LinearProgressIndicator(),
            ],
            const SizedBox(height: 8),
            const Text(
              'The server sets the event date and time. Guards cannot edit timestamps.',
              style: TextStyle(
                fontSize: 12,
                color: Colors.grey,
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _recentRecords() {
    if (records.isEmpty) {
      return const Card(
        child: Padding(
          padding: EdgeInsets.all(18),
          child: Text('No gate records have been submitted yet.'),
        ),
      );
    }

    return Card(
      child: Column(
        children: records.take(30).map((record) {
          final isEntry = record['event_type'] == 'ENTRY';

          return ListTile(
            leading: CircleAvatar(
              backgroundColor: isEntry
                  ? Colors.green.withValues(alpha: 0.12)
                  : Colors.orange.withValues(alpha: 0.12),
              child: Icon(
                isEntry ? Icons.login : Icons.logout,
                color: isEntry ? Colors.green : Colors.orange,
              ),
            ),
            title: Text(
              record['student_name']?.toString() ?? 'Unknown student',
              style: const TextStyle(fontWeight: FontWeight.w600),
            ),
            subtitle: Text(
              '${record['guard_name'] ?? 'Guard'} · ${_formatTimestamp(record['occurred_at'])}',
            ),
            trailing: Text(
              isEntry ? 'ENTRY' : 'EXIT',
              style: TextStyle(
                fontWeight: FontWeight.bold,
                color: isEntry ? Colors.green : Colors.orange,
              ),
            ),
          );
        }).toList(),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Gate Monitor'),
        actions: [
          IconButton(
            tooltip: 'Refresh records',
            onPressed: loading ? null : () => _loadData(),
            icon: const Icon(Icons.refresh),
          ),
          IconButton(
            tooltip: 'Log out',
            onPressed: () => widget.onLogout(context),
            icon: const Icon(Icons.logout),
          ),
        ],
      ),
      body: loading
          ? const Center(child: CircularProgressIndicator())
          : errorMessage != null
              ? Center(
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
                        const SizedBox(height: 16),
                        FilledButton(
                          onPressed: () => _loadData(),
                          child: const Text('Try again'),
                        ),
                      ],
                    ),
                  ),
                )
              : RefreshIndicator(
                  onRefresh: () => _loadData(showLoader: false),
                  child: ListView(
                    padding: const EdgeInsets.all(16),
                    children: [
                      Text(
                        guardName,
                        style: const TextStyle(
                          fontSize: 20,
                          fontWeight: FontWeight.bold,
                        ),
                      ),
                      Text(
                        guardCode.isEmpty
                            ? 'Security Guard'
                            : 'Guard ID: $guardCode',
                        style: const TextStyle(color: Colors.grey),
                      ),
                      const SizedBox(height: 18),

                      _messSelectionCard(),
                      const SizedBox(height: 14),

                      // Live student status totals.
                      Row(
                        children: [
                          _metricCard(
                            'Inside',
                            insideCount,
                            Colors.green,
                          ),
                          _metricCard(
                            'Outside',
                            outsideCount,
                            Colors.orange,
                          ),
                          _metricCard(
                            'Unrecorded',
                            unrecordedCount,
                            Colors.grey,
                          ),
                        ],
                      ),

                      const SizedBox(height: 20),

                      const Text(
                        'Find student',
                        style: TextStyle(
                          fontWeight: FontWeight.bold,
                          fontSize: 17,
                        ),
                      ),
                      const SizedBox(height: 8),

                      TextField(
                        decoration: const InputDecoration(
                          prefixIcon: Icon(Icons.search),
                          hintText: 'Search by name, ID or room',
                          border: OutlineInputBorder(),
                        ),
                        onChanged: (value) {
                          setState(() {
                            searchQuery = value;
                          });
                        },
                      ),

                      const SizedBox(height: 10),

                      if (filteredMembers.isEmpty)
                        const Padding(
                          padding: EdgeInsets.all(16),
                          child: Text('No matching active students found.'),
                        )
                      else
                        ...filteredMembers.map(_studentStatusCard),

                      const SizedBox(height: 12),

                      if (selectedMember != null)
                        _selectedStudentCard(selectedMember!),

                      const SizedBox(height: 22),

                      const Text(
                        'Latest gate records',
                        style: TextStyle(
                          fontWeight: FontWeight.bold,
                          fontSize: 18,
                        ),
                      ),

                      const SizedBox(height: 8),

                      _recentRecords(),
                    ],
                  ),
                ),
    );
  }
}
, caseSensitive: false)
        .hasMatch(normalized);
    final isoValue = hasTimezone ? normalized : '${normalized}Z';
    final parsed = DateTime.tryParse(isoValue);

    if (parsed == null) return 'Time unavailable';

    final date = parsed.toLocal();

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
      'Dec',
    ];

    final hour = date.hour % 12 == 0 ? 12 : date.hour % 12;
    final minute = date.minute.toString().padLeft(2, '0');
    final period = date.hour >= 12 ? 'PM' : 'AM';

    return '${date.day} ${months[date.month - 1]} ${date.year}'
        ' · $hour:$minute $period';
  }

  Future<void> _recordEvent(String eventType) async {
    final member = selectedMember;

    if (member == null) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Please select a student first.')),
      );
      return;
    }

    if (submitting) return;
    if (selectedMessId == null) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Select an assigned mess first.')),
      );
      return;
    }

    final membershipId = int.parse(
      member['membership_id'].toString(),
    );

    final latest = _latestEventFor(membershipId);
    final latestType = latest?['event_type']?.toString();

    // Prevent duplicate consecutive actions in the UI.
    if (latestType == eventType) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            eventType == 'ENTRY'
                ? 'This student is already marked inside.'
                : 'This student is already marked outside.',
          ),
        ),
      );
      return;
    }

    setState(() => submitting = true);

    try {
      final result = await smartMessApi.post('/gate-events', {
        'mess_id': int.parse(selectedMessId!),
        'membership_id': membershipId,
        'event_type': eventType,
      });

      await _loadData(showLoader: false);

      if (!mounted) return;

      final serverTime = _formatTimestamp(result['server_time']);

      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            '${eventType == 'ENTRY' ? 'Entry' : 'Exit'} recorded successfully · $serverTime',
          ),
        ),
      );
    } catch (error) {
      if (!mounted) return;

      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text('Could not record event: $error'),
        ),
      );
    } finally {
      if (mounted) {
        setState(() => submitting = false);
      }
    }
  }

  Widget _messSelectionCard() {
    if (assignedMesses.isEmpty || selectedMessId == null) {
      return const SizedBox.shrink();
    }

    String messLabel(Map<String, dynamic> mess) {
      final name = mess['mess_name']?.toString().trim() ?? '';
      final code = mess['mess_code']?.toString().trim() ?? '';
      if (name.isEmpty) return code.isEmpty ? 'Assigned mess' : code;
      return code.isEmpty ? name : '$name · $code';
    }

    final selected = assignedMesses.firstWhere(
      (mess) => mess['mess_id']?.toString() == selectedMessId,
      orElse: () => assignedMesses.first,
    );

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Text('Assigned mess', style: TextStyle(fontWeight: FontWeight.bold)),
            const SizedBox(height: 8),
            if (assignedMesses.length == 1)
              Text(messLabel(selected))
            else
              DropdownButtonFormField<String>(
                initialValue: selectedMessId,
                isExpanded: true,
                decoration: const InputDecoration(
                  border: OutlineInputBorder(),
                  contentPadding: EdgeInsets.symmetric(horizontal: 12, vertical: 10),
                ),
                items: assignedMesses.map((mess) {
                  final id = mess['mess_id'].toString();
                  return DropdownMenuItem<String>(
                    value: id,
                    child: Text(messLabel(mess), overflow: TextOverflow.ellipsis),
                  );
                }).toList(),
                onChanged: loading || submitting
                    ? null
                    : (value) {
                        if (value != null && value != selectedMessId) {
                          _loadData(messId: value);
                        }
                      },
              ),
          ],
        ),
      ),
    );
  }

  Widget _metricCard(String label, int value, Color color) {
    return Expanded(
      child: Card(
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Column(
            children: [
              Text(
                value.toString(),
                style: TextStyle(
                  fontSize: 25,
                  fontWeight: FontWeight.bold,
                  color: color,
                ),
              ),
              const SizedBox(height: 4),
              Text(
                label,
                textAlign: TextAlign.center,
                style: const TextStyle(fontSize: 12),
              ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _studentStatusCard(Map<String, dynamic> member) {
    final membershipId = int.parse(
      member['membership_id'].toString(),
    );

    final status = _studentStatus(membershipId);

    Color statusColor;

    if (status == 'Currently inside') {
      statusColor = Colors.green;
    } else if (status == 'Currently outside') {
      statusColor = Colors.orange;
    } else {
      statusColor = Colors.grey;
    }

    final selected = membershipId.toString() == selectedMembershipId;

    return Card(
      color: selected ? const Color(0xFFE6F3EC) : null,
      child: ListTile(
        selected: selected,
        onTap: () {
          setState(() {
            selectedMembershipId = membershipId.toString();
          });
        },
        leading: CircleAvatar(
          child: Text(
            (member['full_name']?.toString().isNotEmpty ?? false)
                ? member['full_name'].toString()[0].toUpperCase()
                : '?',
          ),
        ),
        title: Text(
          member['full_name']?.toString() ?? 'Unknown student',
          style: const TextStyle(fontWeight: FontWeight.bold),
        ),
        subtitle: Text(
          '${member['login_id'] ?? ''} · ${member['room_label'] ?? 'No room'}',
        ),
        trailing: Icon(
          Icons.circle,
          size: 12,
          color: statusColor,
        ),
      ),
    );
  }

  Widget _selectedStudentCard(Map<String, dynamic> member) {
    final membershipId = int.parse(
      member['membership_id'].toString(),
    );

    final latest = _latestEventFor(membershipId);
    final status = _studentStatus(membershipId);

    final isInside = latest?['event_type'] == 'ENTRY';
    final isOutside = latest?['event_type'] == 'EXIT';

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Text(
              'Selected student',
              style: TextStyle(
                fontWeight: FontWeight.bold,
                color: Colors.grey,
              ),
            ),
            const SizedBox(height: 12),
            Row(
              children: [
                CircleAvatar(
                  radius: 24,
                  child: Text(
                    member['full_name'].toString()[0].toUpperCase(),
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        member['full_name']?.toString() ?? '',
                        style: const TextStyle(
                          fontWeight: FontWeight.bold,
                          fontSize: 17,
                        ),
                      ),
                      Text(
                        '${member['login_id'] ?? ''} · ${member['room_label'] ?? 'No room'}',
                        style: const TextStyle(color: Colors.grey),
                      ),
                    ],
                  ),
                ),
              ],
            ),
            const SizedBox(height: 14),
            Container(
              padding: const EdgeInsets.symmetric(
                horizontal: 12,
                vertical: 8,
              ),
              decoration: BoxDecoration(
                color: isInside
                    ? Colors.green.withValues(alpha: 0.12)
                    : isOutside
                        ? Colors.orange.withValues(alpha: 0.12)
                        : Colors.grey.withValues(alpha: 0.12),
                borderRadius: BorderRadius.circular(20),
              ),
              child: Text(
                status,
                style: TextStyle(
                  fontWeight: FontWeight.w600,
                  color: isInside
                      ? Colors.green.shade800
                      : isOutside
                          ? Colors.orange.shade800
                          : Colors.grey.shade700,
                ),
              ),
            ),
            if (latest != null) ...[
              const SizedBox(height: 8),
              Text(
                'Last event: ${latest['event_type']} · ${_formatTimestamp(latest['occurred_at'])}',
                style: const TextStyle(
                  color: Colors.grey,
                  fontSize: 12,
                ),
              ),
            ],
            const SizedBox(height: 18),
            Row(
              children: [
                Expanded(
                  child: FilledButton.icon(
                    onPressed: submitting || isInside
                        ? null
                        : () => _recordEvent('ENTRY'),
                    icon: const Icon(Icons.login),
                    label: const Text('Record entry'),
                  ),
                ),
                const SizedBox(width: 10),
                Expanded(
                  child: OutlinedButton.icon(
                    onPressed: submitting || isOutside
                        ? null
                        : () => _recordEvent('EXIT'),
                    icon: const Icon(Icons.logout),
                    label: const Text('Record exit'),
                  ),
                ),
              ],
            ),
            if (submitting) ...[
              const SizedBox(height: 12),
              const LinearProgressIndicator(),
            ],
            const SizedBox(height: 8),
            const Text(
              'The server sets the event date and time. Guards cannot edit timestamps.',
              style: TextStyle(
                fontSize: 12,
                color: Colors.grey,
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _recentRecords() {
    if (records.isEmpty) {
      return const Card(
        child: Padding(
          padding: EdgeInsets.all(18),
          child: Text('No gate records have been submitted yet.'),
        ),
      );
    }

    return Card(
      child: Column(
        children: records.take(30).map((record) {
          final isEntry = record['event_type'] == 'ENTRY';

          return ListTile(
            leading: CircleAvatar(
              backgroundColor: isEntry
                  ? Colors.green.withValues(alpha: 0.12)
                  : Colors.orange.withValues(alpha: 0.12),
              child: Icon(
                isEntry ? Icons.login : Icons.logout,
                color: isEntry ? Colors.green : Colors.orange,
              ),
            ),
            title: Text(
              record['student_name']?.toString() ?? 'Unknown student',
              style: const TextStyle(fontWeight: FontWeight.w600),
            ),
            subtitle: Text(
              '${record['guard_name'] ?? 'Guard'} · ${_formatTimestamp(record['occurred_at'])}',
            ),
            trailing: Text(
              isEntry ? 'ENTRY' : 'EXIT',
              style: TextStyle(
                fontWeight: FontWeight.bold,
                color: isEntry ? Colors.green : Colors.orange,
              ),
            ),
          );
        }).toList(),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Gate Monitor'),
        actions: [
          IconButton(
            tooltip: 'Refresh records',
            onPressed: loading ? null : () => _loadData(),
            icon: const Icon(Icons.refresh),
          ),
          IconButton(
            tooltip: 'Log out',
            onPressed: () => widget.onLogout(context),
            icon: const Icon(Icons.logout),
          ),
        ],
      ),
      body: loading
          ? const Center(child: CircularProgressIndicator())
          : errorMessage != null
              ? Center(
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
                        const SizedBox(height: 16),
                        FilledButton(
                          onPressed: () => _loadData(),
                          child: const Text('Try again'),
                        ),
                      ],
                    ),
                  ),
                )
              : RefreshIndicator(
                  onRefresh: () => _loadData(showLoader: false),
                  child: ListView(
                    padding: const EdgeInsets.all(16),
                    children: [
                      Text(
                        guardName,
                        style: const TextStyle(
                          fontSize: 20,
                          fontWeight: FontWeight.bold,
                        ),
                      ),
                      Text(
                        guardCode.isEmpty
                            ? 'Security Guard'
                            : 'Guard ID: $guardCode',
                        style: const TextStyle(color: Colors.grey),
                      ),
                      const SizedBox(height: 18),

                      _messSelectionCard(),
                      const SizedBox(height: 14),

                      // Live student status totals.
                      Row(
                        children: [
                          _metricCard(
                            'Inside',
                            insideCount,
                            Colors.green,
                          ),
                          _metricCard(
                            'Outside',
                            outsideCount,
                            Colors.orange,
                          ),
                          _metricCard(
                            'Unrecorded',
                            unrecordedCount,
                            Colors.grey,
                          ),
                        ],
                      ),

                      const SizedBox(height: 20),

                      const Text(
                        'Find student',
                        style: TextStyle(
                          fontWeight: FontWeight.bold,
                          fontSize: 17,
                        ),
                      ),
                      const SizedBox(height: 8),

                      TextField(
                        decoration: const InputDecoration(
                          prefixIcon: Icon(Icons.search),
                          hintText: 'Search by name, ID or room',
                          border: OutlineInputBorder(),
                        ),
                        onChanged: (value) {
                          setState(() {
                            searchQuery = value;
                          });
                        },
                      ),

                      const SizedBox(height: 10),

                      if (filteredMembers.isEmpty)
                        const Padding(
                          padding: EdgeInsets.all(16),
                          child: Text('No matching active students found.'),
                        )
                      else
                        ...filteredMembers.map(_studentStatusCard),

                      const SizedBox(height: 12),

                      if (selectedMember != null)
                        _selectedStudentCard(selectedMember!),

                      const SizedBox(height: 22),

                      const Text(
                        'Latest gate records',
                        style: TextStyle(
                          fontWeight: FontWeight.bold,
                          fontSize: 18,
                        ),
                      ),

                      const SizedBox(height: 8),

                      _recentRecords(),
                    ],
                  ),
                ),
    );
  }
}
