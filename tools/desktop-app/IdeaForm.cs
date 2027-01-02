namespace MindCollector.Desktop;

/// <summary>
/// The suggestion box (0.10.0): what a player would like MindCollector to do. Sent through the notes (NoteBook, kind
/// "idea"), so one written offline is kept and goes later. It reaches the morning check email, never a game's card.
/// </summary>
internal sealed class IdeaForm : Form
{
    private readonly TextBox _box;

    public string Idea => _box.Text.Trim();

    public IdeaForm()
    {
        Text = "Ideas for MindCollector";
        Icon = Theme.AppIcon();
        BackColor = Theme.Panel;
        ForeColor = Theme.Ink;
        Font = Theme.Ui;
        ClientSize = new Size(480, 258);
        FormBorderStyle = FormBorderStyle.FixedDialog;
        MaximizeBox = MinimizeBox = false;
        StartPosition = FormStartPosition.CenterParent;
        Theme.DarkTitleBar(this);

        var help = new Label { Text = "What should it do that it doesn't, or what is hard to follow?", AutoSize = true, MaximumSize = new Size(440, 0), Location = new Point(20, 18), ForeColor = Theme.Muted };
        var well = new Panel { Location = new Point(20, 48), Size = new Size(440, 138), BackColor = Theme.Raised, Padding = new Padding(10) };
        _box = new TextBox { Dock = DockStyle.Fill, Multiline = true, AcceptsReturn = true, MaxLength = 4000, BackColor = Theme.Raised, ForeColor = Theme.Ink, BorderStyle = BorderStyle.None, AccessibleName = "Your idea" };
        well.Controls.Add(_box);
        var send = Theme.Button("Send", primary: true);
        var no = Theme.Button("Cancel");
        send.DialogResult = DialogResult.OK;
        no.DialogResult = DialogResult.Cancel;
        send.Location = new Point(460 - send.Width, 204);
        no.Location = new Point(send.Left - 10 - no.Width, 204);
        send.Enabled = false;
        _box.TextChanged += (_, _) => send.Enabled = Idea.Length > 0;
        Controls.AddRange([help, well, no, send]);
        CancelButton = no;
        ActiveControl = _box;
    }
}
