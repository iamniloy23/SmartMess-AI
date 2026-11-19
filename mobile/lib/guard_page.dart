import 'package:flutter/material.dart';
import 'student_pages.dart';

class GuardPage extends StatefulWidget {
  const GuardPage({super.key});
  @override State<GuardPage> createState() => _GuardPageState();
}

class _GuardPageState extends State<GuardPage> {
  final search = TextEditingController(text: 'Niloy');
  String selected = 'Niloy Devnath';
  bool isInside = false;
  final records = <String>['08:15 · Niloy D. — Entry', '08:32 · Karim H. — Exit', '09:15 · Rahim A. — Entry'];
  @override void dispose() { search.dispose(); super.dispose(); }
  void record(bool entry) {
    setState(() {
      isInside = entry;
      final now = TimeOfDay.now().format(context);
      records.insert(0, '$now · ${selected.split(' ').first} — ${entry ? 'Entry' : 'Exit'}');
    });
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('${entry ? 'Entry' : 'Exit'} recorded. Server timestamp will be used when API is connected.')));
  }
  @override Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('Gate'), actions: const [Padding(padding: EdgeInsets.only(right: 16), child: Center(child: Text('Guard · G0001', style: TextStyle(color: Color(0xFF687771))))) ]),
    body: ListView(padding: const EdgeInsets.all(18), children: [
      const Row(children: [Expanded(child: MetricCard(label: 'Inside', value: '32')), SizedBox(width: 10), Expanded(child: MetricCard(label: 'Outside', value: '16'))]),
      const SizedBox(height: 18), const Text('Find student', style: TextStyle(fontWeight: FontWeight.bold)), const SizedBox(height: 8),
      TextField(controller: search, decoration: const InputDecoration(prefixIcon: Icon(Icons.search), hintText: 'Search by name or ID'), onChanged: (v) => setState(() => selected = v.toLowerCase().contains('karim') ? 'Karim Hasan' : v.toLowerCase().contains('rahim') ? 'Rahim Ahmed' : 'Niloy Devnath')),
      const SizedBox(height: 12), InfoCard(child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        const Row(children: [CircleAvatar(backgroundColor: Color(0xFF0D352B), child: Text('ND', style: TextStyle(color: Colors.white))), SizedBox(width: 12), Expanded(child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [Text('Niloy Devnath', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 18)), Text('STU1025 · Room A-203', style: TextStyle(color: smMuted))]))]),
        const SizedBox(height: 12), StatusPill(isInside ? 'Currently inside' : 'Currently outside', color: isInside ? const Color(0xFFDDF2E8) : const Color(0xFFFFEBCB)), const SizedBox(height: 14),
        FilledButton(onPressed: isInside ? null : () => record(true), child: const Text('Record entry')),
        const SizedBox(height: 10), OutlinedButton(onPressed: isInside ? () => record(false) : null, child: const Text('Record exit')),
        const SizedBox(height: 8), const Text('Date and time are set by the server when you tap. They cannot be edited here.', style: TextStyle(color: smMuted)),
      ])),
      const SizedBox(height: 18), const Text('Latest records', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 18)),
      const SizedBox(height: 6), ...records.map((r) => Padding(padding: const EdgeInsets.symmetric(vertical: 9), child: Text(r, style: const TextStyle(fontSize: 15)))),
    ]),
  );
}
