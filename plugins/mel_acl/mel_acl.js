/**
 * ACL plugin script
 *
 * @version @package_version@
 * @author Aleksander Machniak <alec@alec.pl>
 */

if (window.rcmail) {
  rcmail.addEventListener('init', function () {
    var inst;

    // Enable create before initializing the ACL list/autocomplete, so a failure
    // in either initializer cannot leave the add button disabled.
    rcmail.enable_command(
      'acl-create',
      'acl-save',
      'acl-cancel',
      'acl-mode-switch',
      true,
    );

    if (rcmail.gui_objects.acltable) {
      rcmail.acl_list_init();
      inst = rcmail.is_framed() ? parent.rcmail : rcmail;

      // The ACL form can be reloaded in another iframe when switching BALs.
      // Remove the previous frame's listener before binding the current one.
      if (inst._melAclRecipientRightsHandler) {
        inst.removeEventListener(
          'autocomplete_insert',
          inst._melAclRecipientRightsHandler,
        );
        delete inst._melAclRecipientRightsHandler;
      }

      // enable autocomplete on user input
      if (rcmail.env.acl_users_source) {
        if (rcmail.env.type.indexOf('group') !== -1) {
          inst.init_address_input_events($('#acluser'), {
            action: 'settings/plugin.acl-autocomplete-group',
          });
        } else {
          inst.init_address_input_events($('#acluser'), {
            action: 'settings/plugin.acl-autocomplete',
          });
        }

        // pass config settings and localized texts to autocomplete context
        inst.set_env({
          autocomplete_max: rcmail.env.autocomplete_max,
          autocomplete_min_length: rcmail.env.autocomplete_min_length,
        });
        inst.add_label('autocompletechars', rcmail.labels.autocompletechars);
        inst.add_label('autocompletemore', rcmail.labels.autocompletemore);

        // Fix inserted value and refresh rights for the selected beneficiary.
        inst._melAclRecipientRightsHandler = function (e) {
          if (!e.field || e.field.id !== 'acluser') return;

          e.field.value = e.insert.replace(/[ ,;]+$/, '');
          clearTimeout(rcmail.acl_policy_timer);
          rcmail.acl_refresh_recipient_rights(e.field.value);
        };
        inst.addEventListener(
          'autocomplete_insert',
          inst._melAclRecipientRightsHandler,
        );
      }
    }

    rcmail.enable_command('acl-delete', 'acl-edit', false);

    rcmail.addEventListener('acl.onclose', rcmail.acl_on_close);

    if (rcmail.env.acl_advanced) $('#acl-switch').addClass('selected');
  });
}

rcube_webmail.prototype.acl_on_close = function () {
  const QUERRY = '#listview-float-right';

  let $querry = $(QUERRY);

  let context = window;
  if ($querry.length === 0) {
    let i = 0;
    while ($querry.length === 0 && context !== top) {
      if (i++ >= 10) break;

      context = parent;
      $querry = context.$(QUERRY);
    }

    if ($querry.length !== 0) $querry.css('display', 'none');
  } else $querry.css('display', 'none');
};

// Display new-entry form
rcube_webmail.prototype.acl_create = function () {
  this.acl_init_form();
};

// Display ACL edit form
rcube_webmail.prototype.acl_edit = function () {
  // @TODO: multi-row edition
  var id = this.acl_list.get_single_selection();
  if (id) this.acl_init_form(id);
};

// ACL entry delete
rcube_webmail.prototype.acl_delete = function () {
  var users = this.acl_get_usernames();

  if (
    users &&
    users.length &&
    confirm(this.get_label('mel_acl.deleteconfirm'))
  ) {
    this.http_post(
      'settings/plugin.acl',
      {
        _act: 'delete',
        _user: users.join('###'),
        _mbox: this.env.mailbox,
        _type: this.env.type,
      },
      this.set_busy(true, 'mel_acl.deleting'),
    );
  }
};

// Save ACL data
rcube_webmail.prototype.acl_save = function () {
  var user = $('#acluser', this.acl_form).val(),
    rights = '',
    type,
    data,
    objects = '';

  if (this.env.type && this.env.type === 'm2mailbox') {
    $(
      this.env.acl_advanced ? '#advancedrights :radio' : '#simplerights :radio',
      this.acl_form,
    ).map(function () {
      if (this.checked) rights += this.value;
    });
    $(
      this.env.acl_advanced
        ? '#advancedrights :checkbox'
        : '#simplerights :checkbox',
      this.acl_form,
    ).map(function () {
      if (this.checked) {
        if (objects !== '') objects += ',';
        objects += this.value;
      }
    });
  } else {
    $(
      this.env.acl_advanced
        ? '#advancedrights :checkbox'
        : '#simplerights :checkbox',
      this.acl_form,
    ).map(function () {
      if (this.checked) rights += this.value;
    });
  }

  if ((type = $('input:checked[name=usertype]', this.acl_form).val())) {
    if (type !== 'user') user = type;
  }

  if (!user) {
    alert(this.get_label('mel_acl.nouser'));
    return;
  }
  if (!rights) {
    alert(this.get_label('mel_acl.norights'));
    return;
  }

  data = {
    _act: 'save',
    _user: user,
    _acl: rights,
    _objects: objects,
    _mbox: this.env.mailbox,
    _type: this.env.type,
  };

  if (this.acl_id) {
    data._old = this.acl_id;
  }

  this.http_post(
    'settings/plugin.acl',
    data,
    this.set_busy(true, 'mel_acl.saving'),
  );
};

// Cancel/Hide form
rcube_webmail.prototype.acl_cancel = function () {
  this.ksearch_blur();
  this.acl_popup.dialog('close');
};

// Update data after save (and hide form)
rcube_webmail.prototype.acl_update = function (o) {
  // delete old row
  if (o.old) this.acl_remove_row(o.old);
  // make sure the same ID doesn't exist
  else if (this.env.acl[o.id]) this.acl_remove_row(o.id);

  // add new row
  this.acl_add_row(o, true);
  // hide autocomplete popup
  this.ksearch_blur();
  // hide form
  this.acl_popup.dialog('close');
};

// Switch table display mode
rcube_webmail.prototype.acl_mode_switch = function (/*elem*/) {
  this.env.acl_advanced = !this.env.acl_advanced;
  this.enable_command('acl-delete', 'acl-edit', false);
  this.http_request(
    'settings/plugin.acl',
    '_act=list' +
      '&_mode=' +
      (this.env.acl_advanced ? 'advanced' : 'simple') +
      '&_mbox=' +
      urlencode(this.env.mailbox),
    +'&_type=' + urlencode(this.env.type),
    this.set_busy(true, 'loading'),
  );
};

// ACL table initialization
rcube_webmail.prototype.acl_list_init = function () {
  var method = this.env.acl_advanced ? 'addClass' : 'removeClass';

  $('#acl-switch')[method]('selected');
  $(this.gui_objects.acltable)[method]('advanced');

  // eslint-disable-next-line new-cap
  this.acl_list = new rcube_list_widget(this.gui_objects.acltable, {
    multiselect: true,
    draggable: false,
    keyboard: true,
  });
  this.acl_list
    .addEventListener('select', function (o) {
      rcmail.acl_list_select(o);
    })
    .addEventListener('dblclick', function (o) {
      rcmail.acl_list_dblclick(o);
    })
    .addEventListener('keypress', function (o) {
      rcmail.acl_list_keypress(o);
    })
    .init();
};

// ACL table row selection handler
rcube_webmail.prototype.acl_list_select = function (list) {
  rcmail.enable_command('acl-delete', list.selection.length > 0);
  rcmail.enable_command('acl-edit', list.selection.length === 1);
  list.focus();
};

// ACL table double-click handler
rcube_webmail.prototype.acl_list_dblclick = function (/*list*/) {
  this.acl_edit();
};

// ACL table keypress handler
rcube_webmail.prototype.acl_list_keypress = function (list) {
  if (list.key_pressed === list.ENTER_KEY) this.command('acl-edit');
  else if (
    list.key_pressed === list.DELETE_KEY ||
    list.key_pressed === list.BACKSPACE_KEY
  )
    if (!this.acl_form || !this.acl_form.is(':visible'))
      this.command('acl-delete');
};

// Reloads ACL table
rcube_webmail.prototype.acl_list_update = function (html) {
  $(this.gui_objects.acltable).html(html);
  this.acl_list_init();
};

// Returns names of users in selected rows
rcube_webmail.prototype.acl_get_usernames = function () {
  var users = [],
    n,
    len,
    cell,
    row,
    list = this.acl_list,
    selection = list.get_selection();

  for (n = 0, len = selection.length; n < len; n++) {
    if (
      this.env.acl_specials.length &&
      $.inArray(selection[n], this.env.acl_specials) >= 0
    ) {
      users.push(selection[n]);
    } else if ((row = list.rows[selection[n]])) {
      cell = $('td.user', row.obj);
      if (cell.length === 1) users.push(cell.attr('data-uid') || cell.text());
    }
  }

  return users;
};

// Removes ACL table row
rcube_webmail.prototype.acl_remove_row = function (id) {
  var list = this.acl_list;

  list.remove_row(id);
  list.clear_selection();

  // we don't need it anymore (remove id conflict)
  $('#rcmrow' + id).remove();
  this.env.acl[id] = null;

  this.enable_command('acl-delete', list.selection.length > 0);
  this.enable_command('acl-edit', list.selection.length === 1);
};

// Adds ACL table row
rcube_webmail.prototype.acl_add_row = function (o, sel) {
  var n,
    len,
    ids = [],
    spec = [],
    id = o.id,
    list = this.acl_list,
    items = this.env.acl_advanced ? [] : this.env.acl_items,
    table = this.gui_objects.acltable,
    row = $('thead > tr', table).clone();

  // Update new row
  $('th', row).map(function () {
    var td = $('<td>'),
      title = $(this).attr('title') || o.title,
      cl = this.className.replace(/^acl/, '');

    if (title) td.attr('title', title);

    if (items && items[cl]) cl = items[cl];

    if (cl === 'user')
      td.addClass(cl)
        .attr('data-uid', o.username)
        .append($('<a>').text(o.display));
    else
      td.addClass(this.className + ' ' + rcmail.acl_class(o.acl, cl)).text('');

    $(this).replaceWith(td);
  });

  row.attr('id', 'rcmrow' + id);
  row = row.get(0);

  this.env.acl[id] = o.acl;

  // sorting... (create an array of user identifiers, then sort it)
  for (n in this.env.acl) {
    if (this.env.acl[n]) {
      if (
        this.env.acl_specials.length &&
        $.inArray(n, this.env.acl_specials) >= 0
      )
        spec.push(n);
      else ids.push(n);
    }
  }
  ids.sort();
  // specials on the top
  ids = spec.concat(ids);

  // find current id
  for (n = 0, len = ids.length; n < len; n++) if (ids[n] === id) break;

  // add row
  if (n && n < len) {
    $('#rcmrow' + ids[n - 1]).after(row);
    list.init_row(row);
    list.rowcount++;
  } else list.insert_row(row);

  if (sel) list.select_row(o.id);
};

// Initializes and shows ACL create/edit form
rcube_webmail.prototype.acl_init_form = function (id) {
  var ul,
    row,
    td,
    val = '',
    type = 'user',
    li_elements,
    body = $('body'),
    adv_ul = $('#advancedrights'),
    sim_ul = $('#simplerights'),
    name_input = $('#acluser'),
    type_list = $('#usertype');

  if (!this.acl_form) {
    const fn = function () {
      $('input[value="user"]').prop('checked', true);
    };
    name_input.click(fn).keypress(fn);
  }

  this.acl_form = $('#aclform');

  if (this.env.type === 'm2mailbox') {
    // The form is moved out of the popup and reused after each save. Bind to
    // the input itself each time it opens so the policy lookup keeps working
    // on subsequent create/edit attempts too.
    name_input
      .off('.aclpolicy')
      .on('input.aclpolicy', function () {
        clearTimeout(rcmail.acl_policy_timer);
        // Invalidate any result for the previous value while the user types.
        rcmail.env.acl_policy_reqid = (rcmail.env.acl_policy_reqid || 0) + 1;
        rcmail.env.acl_policy_last_key = null;
        rcmail.env.acl_policy_request_mailbox = null;
        rcmail.acl_recipient_rights([]);
        rcmail.acl_policy_timer = setTimeout(function () {
          rcmail.acl_refresh_recipient_rights(name_input.val());
        }, 300);
      })
      .on('blur.aclpolicy', function () {
        // Resolve manual entries immediately when the user leaves the field.
        setTimeout(function () {
          clearTimeout(rcmail.acl_policy_timer);
          rcmail.acl_refresh_recipient_rights(name_input.val());
        }, 0);
      });
  }

  // Hide unused items
  if (this.env.acl_advanced) {
    adv_ul.show();
    sim_ul.hide();
    ul = adv_ul;
  } else {
    sim_ul.show();
    adv_ul.hide();
    ul = sim_ul;
  }

  // initialize form fields
  //li_elements = $(':checkbox', ul);
  // PAMELA - Radio button pour les mailboxes
  if (this.env.type && this.env.type === 'm2mailbox')
    li_elements = $(':radio', ul);
  else li_elements = $(':checkbox', ul);
  li_elements.attr('checked', false);

  if (id && (row = this.acl_list.rows[id])) {
    row = row.obj;
    li_elements.map(function () {
      val = this.value;
      td = $('td.' + this.id, row);
      if (td.length && td.hasClass('enabled')) this.checked = true;
    });

    if (
      !this.env.acl_specials.length ||
      $.inArray(id, this.env.acl_specials) < 0
    )
      val = $('td.user', row).attr('data-uid') || $('td.user', row).text();
    else type = id;
  }
  // mark read (lrs) rights by default
  else {
    li_elements
      .filter(function () {
        return this.id.match(/^acl([lrs]|read)$/);
      })
      .prop('checked', true);
  }

  name_input.val(val);
  $('input[value="' + type + '"]').prop('checked', true);
  // Modification du isgroup
  $('#input_hidden_isgroup').val(rcmail.env.isgroup ? 'true' : 'false');

  // PAMELA
  if (this.env.type && this.env.type === 'm2mailbox') {
    $('input[value="calendar"]').prop('checked', false);
    $('input[value="contact"]').prop('checked', false);
    $('input[value="task"]').prop('checked', false);
  }
  for (const key in this.env.acl_objects[val]) {
    $('input[value="' + this.env.acl_objects[val][key] + '"]').prop(
      'checked',
      true,
    );
  }
  // Mantis 4894 disable les droits en fonction des possibilités de la boite
  if (this.env.supported_acls) {
    const data = ['g', 'c', 'e', 'l'];
    for (const key in data) {
      let iterator = data[key];
      if (!this.env.supported_acls.includes(iterator)) {
        $('input[value="' + iterator + '"]').prop('disabled', true);
        $('input[value="' + iterator + '"]')
          .parent()
          .hide();
      }
    }
  }
  if (this.env.type === 'm2mailbox') {
    clearTimeout(this.acl_policy_timer);
    // Invalidate any lookup still in flight from the previous popup opening.
    this.env.acl_policy_reqid = (this.env.acl_policy_reqid || 0) + 1;
    this.env.acl_policy_last_key = null;
    this.env.acl_policy_request_mailbox = null;
    this.acl_reset_recipient_rights(true);
  }
  this.acl_id = id;

  let buttons = {},
    me = this;
  body = document.body;

  buttons[this.gettext('save')] = function (/*e*/) {
    me.command('acl-save');
    rcmail.triggerEvent('acl.onclose');
  };
  buttons[this.gettext('cancel')] = function (/*e*/) {
    me.command('acl-cancel');
    rcmail.triggerEvent('acl.onclose');
  };

  let popup_wrapper = $('<div style="width:480px; min-height:280px"></div>');
  this.acl_form.appendTo(popup_wrapper).show();

  // display it as popup
  this.acl_popup = this.show_popup_dialog(
    popup_wrapper,
    id ? this.gettext('mel_acl.editperms') : this.gettext('mel_acl.newuser'),
    buttons,
    {
      button_classes: ['mainaction'],
      modal: true,
      closeOnEscape: true,
      close: function (/*e, ui*/) {
        clearTimeout(me.acl_policy_timer);
        me.env.acl_policy_reqid = (me.env.acl_policy_reqid || 0) + 1;
        me.env.acl_policy_last_key = null;
        me.env.acl_policy_request_mailbox = null;
        (me.is_framed() ? parent.rcmail : me).ksearch_hide();
        me.acl_form.appendTo(body).hide();
        $(this).remove();
        window.focus(); // focus iframe
        rcmail.triggerEvent('acl.onclose');
      },
    },
  );

  if (type === 'user') name_input.focus();
  else $('input:checked', type_list).focus();

  if (this.env.type === 'm2mailbox' && type === 'user' && val) {
    this.acl_refresh_recipient_rights(val);
  }
};

// Request policy rights for the current ACL beneficiary.
rcube_webmail.prototype.acl_refresh_recipient_rights = function (user) {
  var mailbox,
    request_key,
    reqid,
    request;

  if (this.env.type !== 'm2mailbox') return;

  user = String(user || '').trim();

  if (!user) {
    this.env.acl_policy_reqid = (this.env.acl_policy_reqid || 0) + 1;
    this.env.acl_policy_last_key = null;
    this.env.acl_policy_request_mailbox = null;
    this.acl_recipient_rights([]);
    return;
  }

  mailbox = String(this.env.mailbox || '').trim();
  request_key = JSON.stringify([mailbox, user]);

  // The same beneficiary can receive different rights on another mailbox.
  // Include both values so switching BALs always triggers a fresh lookup.
  if (this.env.acl_policy_last_key === request_key) return;

  reqid = (this.env.acl_policy_reqid || 0) + 1;
  this.env.acl_policy_reqid = reqid;
  this.env.acl_policy_last_key = request_key;
  this.env.acl_policy_request_mailbox = mailbox;

  request = this.http_post('settings/plugin.acl', {
    _act: 'recipient-rights',
    _mbox: mailbox,
    _user: user,
    _reqid: reqid,
  });

  if (request && typeof request.fail === 'function') {
    request.fail(function () {
      if (Number(rcmail.env.acl_policy_reqid) === Number(reqid)) {
        rcmail.env.acl_policy_last_key = null;
      }
    });
  }
};

// Show only rights allowed by the server policy and mailbox capabilities.
rcube_webmail.prototype.acl_recipient_rights = function (
  rights,
  reqid,
  preserve_selection,
) {
  var allowed = Array.isArray(rights) ? rights : [],
    supported = this.env.supported_acls || [];

  if (reqid && Number(reqid) !== Number(this.env.acl_policy_reqid)) return;
  if (
    this.env.acl_policy_request_mailbox &&
    String(this.env.mailbox || '').trim() !== this.env.acl_policy_request_mailbox
  )
    return;

  $('#simplerights :radio, #advancedrights :radio', this.acl_form).each(
    function () {
      var isAllowed =
        allowed.indexOf(this.value) >= 0 &&
        (!supported.length || supported.indexOf(this.value) >= 0);
      this.disabled = !isAllowed;
      if (!isAllowed && !preserve_selection) this.checked = false;
      $(this).closest('li').toggle(isAllowed);
    },
  );
};

// Restore the mailbox's supported rights before resolving a new beneficiary.
rcube_webmail.prototype.acl_reset_recipient_rights = function (
  preserve_selection,
) {
  var supported = this.env.supported_acls || [];

  $('#simplerights :radio, #advancedrights :radio', this.acl_form).each(
    function () {
      var isSupported = !supported.length || supported.indexOf(this.value) >= 0;
      this.disabled = !isSupported;
      if (!preserve_selection) this.checked = false;
      $(this).closest('li').toggle(isSupported);
    },
  );
};

// Returns class name according to ACL comparision result
rcube_webmail.prototype.acl_class = function (acl1, acl2) {
  var i,
    len,
    found = 0;

  acl1 = String(acl1);
  acl2 = String(acl2);

  for (i = 0, len = acl2.length; i < len; i++)
    if (acl1.indexOf(acl2[i]) > -1) found++;

  if (found === len) return 'enabled';
  else if (found) return 'partial';

  return 'disabled';
};
