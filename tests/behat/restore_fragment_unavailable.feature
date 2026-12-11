@block @block_sharing_cart @javascript
Feature: Reject an unavailable Sharing Cart restore form
  As an editing teacher
  I want to know when a copied item or destination is no longer available
  So that I do not accidentally submit an invalid copy

  Scenario: An unavailable restore form leaves the clipboard intact
    Given the following config values are set as admin:
      | show_sharing_cart_basket | 1 | block_sharing_cart |
    Given the following "courses" exist:
      | fullname     | shortname | format | numsections | initsections |
      | Test course  | TEST      | topics | 2           | 1            |
    And the following "activities" exist:
      | activity | name      | course | idnumber | section |
      | page     | Test page | TEST   | testpage | 1       |
    And I log in as "admin"
    And I am on "Test course" course homepage with editing mode on
    And I add the "Sharing Cart" block
    And I wait until "#section-1 .add_to_sharing_cart" "css_element" exists
    And I click on "#section-1 .add_to_sharing_cart" "css_element"
    And I wait until ".modal.show [data-action=save]" "css_element" exists
    And I click on ".modal.show [data-action=save]" "css_element"
    And I run all adhoc tasks
    And I wait until "#block_sharing_cart [data-type=section] [data-action=copy_to_course]" "css_element" exists
    And I click on "#block_sharing_cart [data-type=section] [data-action=copy_to_course]" "css_element"
    And I wait until "#section-0 .clipboard_target" "css_element" exists
    And the Sharing Cart restore form becomes unavailable
    When I click on "#section-0 .clipboard_target" "css_element"
    Then I should see "The item or destination is no longer available. Reload the page and try again."
    And ".modal.show [data-action=save]" "css_element" should not exist
    And ".clipboard:not(.d-none)" "css_element" should be visible
    And "#section-0 .clipboard_target" "css_element" should exist
    And no Sharing Cart restore is queued
    When the Sharing Cart restore form becomes available again
    And I click on "#section-0 .clipboard_target" "css_element"
    Then I wait until ".modal.show [data-action=save]" "css_element" exists
    And no Sharing Cart restore is queued
